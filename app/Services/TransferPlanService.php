<?php

namespace App\Services;

use App\Enums\StrategyType;
use App\Enums\TransferPlanStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\SafetyStock;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\TransferPlan;
use App\Models\TransferPlanAdjustment;
use App\Models\TransferPlanDocument;
use App\Models\TransferPlanPolicyVersion;
use App\Models\TransferRoute;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 跨仓调度建议、人工调整与调拨单生成。
 *
 * 库存口径：来源仓可调拨量 = 启用库位账面库存 - 有效未过期预占 - 安全库存；
 * 当前调拨模型中在途调拨（调拨出库已审核、调拨入库未审核）已从来源仓账面扣减，
 * 因此不在余额上重复扣减，而作为解释字段展示；目标仓在途入库计入已有供给。
 * 计划确认只通过 DocumentService 创建草稿调拨单，不直接改库存。
 */
class TransferPlanService
{
    public function __construct(
        private readonly TransferPlanPolicyService $policies,
        private readonly TransferPlanNumberService $numbers,
        private readonly AgentAuthorizationService $authorizations,
        private readonly DocumentService $documents,
        private readonly CustomStrategyService $strategies,
    ) {}

    /**
     * 只读建议（Agent 默认也能使用，不产生业务写入）。
     *
     * @param  array<string, mixed>  $data
     * @return array{policy_version: TransferPlanPolicyVersion, result: array<string, mixed>}
     */
    public function preview(User $actor, array $data): array
    {
        $this->assertPermission($actor, 'stock.transfer.plan.view');
        $demands = $this->normalizeDemands($data['demands'] ?? null);
        $policy = $this->policies->resolve(
            isset($data['policy_version_id'])
                ? (int) $data['policy_version_id']
                : null,
        );

        return [
            'policy_version' => $policy,
            'result' => $this->computePlan($actor, $demands, $policy),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data): TransferPlan
    {
        $this->assertPermission($actor, 'stock.transfer.plan.create');
        $demands = $this->normalizeDemands($data['demands'] ?? null);
        $requestedPolicyId = isset($data['policy_version_id'])
            ? (int) $data['policy_version_id']
            : null;
        $policy = $this->policies->resolve($requestedPolicyId);
        $key = trim((string) ($data['idempotency_key'] ?? ''));

        if ($key === '') {
            throw new BusinessRuleException('创建跨仓计划必须提供幂等键');
        }

        $remark = isset($data['remark']) ? trim((string) $data['remark']) : null;
        $remark = $remark === '' ? null : $remark;
        $requestHash = $this->requestHash($demands, $requestedPolicyId, $remark);

        try {
            return DB::transaction(function () use (
                $actor,
                $demands,
                $policy,
                $key,
                $requestHash,
                $remark,
            ): TransferPlan {
                $existing = TransferPlan::query()
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->assertSameCreateRequest($existing, $actor, $requestHash);

                    return $existing;
                }

                $result = $this->computePlan($actor, $demands, $policy);

                return TransferPlan::query()->create([
                    'plan_no' => $this->numbers->next(),
                    'status' => TransferPlanStatus::Planned,
                    'policy_version_id' => $policy->getKey(),
                    'strategy_version_id' => $result['strategy_version_id'] ?? null,
                    'idempotency_key' => $key,
                    'request_hash' => $requestHash,
                    'result' => $result,
                    'original_result' => $result,
                    'remark' => $remark,
                    'created_by' => $actor->getKey(),
                ]);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = TransferPlan::query()->where('idempotency_key', $key)->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertSameCreateRequest($existing, $actor, $requestHash);

            return $existing;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function adjust(User $actor, TransferPlan $plan, array $data): TransferPlan
    {
        $this->assertPermission($actor, 'stock.transfer.plan.adjust');
        $reason = trim((string) ($data['reason'] ?? ''));

        if ($reason === '') {
            throw new BusinessRuleException('人工调整必须填写原因');
        }

        $rawDemands = $data['demands'] ?? null;

        if (! is_array($rawDemands) || $rawDemands === []) {
            throw new BusinessRuleException('人工调整至少需要一条需求明细');
        }

        return DB::transaction(function () use ($actor, $plan, $rawDemands, $reason): TransferPlan {
            $locked = TransferPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== TransferPlanStatus::Planned) {
                throw new BusinessRuleException('只有待确认的调拨计划可以人工调整');
            }

            $currentResult = $locked->result;
            $policy = TransferPlanPolicyVersion::query()->findOrFail($locked->policy_version_id);
            $currentDemands = $this->resultDemands($currentResult);
            $demandByKey = [];

            foreach ($currentDemands as $demand) {
                $demandByKey[$demand['target_warehouse_id'].'|'.$demand['item_id']] = $demand;
            }

            /** @var array<string, array<int, string>> $allocationMap */
            $allocationMap = [];
            $candidateSourcesByKey = [];

            foreach ($currentDemands as $demand) {
                $key = $demand['target_warehouse_id'].'|'.$demand['item_id'];
                $allocationMap[$key] = [];
                $candidateSourcesByKey[$key] = $demand['candidate_sources'] ?? [];

                foreach ($demand['allocations'] as $allocation) {
                    $sourceId = (int) ($allocation['source_warehouse_id'] ?? 0);
                    $quantity = Quantity::normalize((string) ($allocation['quantity'] ?? '0'));
                    $allocationMap[$key][$sourceId] = Quantity::add($allocationMap[$key][$sourceId] ?? '0.000', $quantity);
                }
            }

            $adjustedKeys = [];

            foreach ($rawDemands as $rawLine) {
                if (! is_array($rawLine)) {
                    throw new BusinessRuleException('人工调整明细格式无效');
                }

                $targetId = (int) ($rawLine['target_warehouse_id'] ?? 0);
                $itemId = (int) ($rawLine['item_id'] ?? 0);
                $key = $targetId.'|'.$itemId;

                if (! isset($demandByKey[$key])) {
                    throw new BusinessRuleException('人工调整明细不属于该计划');
                }

                if (isset($adjustedKeys[$key])) {
                    throw new BusinessRuleException('同一需求明细不能重复调整');
                }

                $adjustedKeys[$key] = true;
                $rawAllocations = $rawLine['allocations'] ?? null;

                if (! is_array($rawAllocations)) {
                    throw new BusinessRuleException('人工调整来源分配格式无效');
                }

                $newAllocations = [];

                foreach ($rawAllocations as $rawAllocation) {
                    if (! is_array($rawAllocation)) {
                        throw new BusinessRuleException('人工调整来源分配格式无效');
                    }

                    $sourceId = (int) ($rawAllocation['source_warehouse_id'] ?? 0);
                    $rawQuantity = $rawAllocation['quantity'] ?? '0';

                    if ($sourceId <= 0 || ! is_numeric((string) $rawQuantity)) {
                        throw new BusinessRuleException('人工调整来源仓与数量必须有效');
                    }

                    $quantity = Quantity::normalize((string) $rawQuantity);

                    if (! Quantity::isPositive($quantity)) {
                        throw new BusinessRuleException('人工调整数量必须大于 0');
                    }

                    if ($sourceId === $targetId) {
                        throw new BusinessRuleException('来源仓不能与目标仓相同');
                    }

                    $newAllocations[$sourceId] = Quantity::add($newAllocations[$sourceId] ?? '0.000', $quantity);
                }

                $allocationMap[$key] = $newAllocations;
            }

            $baseDemands = [];

            foreach ($currentDemands as $demand) {
                $key = $demand['target_warehouse_id'].'|'.$demand['item_id'];
                $baseDemands[] = [
                    'target_warehouse_id' => (int) $demand['target_warehouse_id'],
                    'item_id' => (int) $demand['item_id'],
                    'to_location_id' => $demand['to_location_id'] === null ? null : (int) $demand['to_location_id'],
                    'requested_quantity' => (string) $demand['requested_quantity'],
                    'candidate_sources' => $candidateSourcesByKey[$key] ?? [],
                    'allocation_map' => $allocationMap[$key] ?? [],
                ];
            }

            $adjustedResult = $this->materializePlanFromAllocations($actor, $baseDemands, $policy);
            $adjustedResult['strategy_version_id'] = $locked->strategy_version_id;
            TransferPlanAdjustment::query()->create([
                'transfer_plan_id' => $locked->getKey(),
                'actor_id' => $actor->getKey(),
                'original_result' => $currentResult,
                'adjusted_result' => $adjustedResult,
                'reason' => $reason,
                'created_at' => now(),
            ]);
            $locked->update(['result' => $adjustedResult]);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function confirm(User $actor, TransferPlan $plan): TransferPlan
    {
        if (! $actor->is_agent) {
            if (! $actor->hasPermission('stock.transfer.plan.confirm')
                || ! $actor->hasPermission('stock.transfer.create')) {
                throw new AuthorizationException('没有权限确认跨仓计划');
            }
        }

        return DB::transaction(function () use ($actor, $plan): TransferPlan {
            $locked = TransferPlan::query()->whereKey($plan->getKey())->lockForUpdate()->firstOrFail();
            $policy = TransferPlanPolicyVersion::query()->findOrFail($locked->policy_version_id);
            $result = $locked->result;

            if (! in_array($locked->status, [TransferPlanStatus::Planned, TransferPlanStatus::Confirmed], true)) {
                throw new BusinessRuleException('当前计划状态不能确认');
            }

            $warehouseQuantities = $this->warehouseQuantities($result);

            foreach (array_keys($warehouseQuantities) as $warehouseId) {
                $warehouseId = (int) $warehouseId;
                WarehouseAccess::assert($actor, $warehouseId);

                if ($actor->is_agent) {
                    $this->authorizations->assertAuthorized(
                        $actor,
                        $warehouseId,
                        'create_transfer',
                        $warehouseQuantities[$warehouseId],
                    );
                }
            }

            if ($locked->status === TransferPlanStatus::Confirmed) {
                return $locked;
            }

            $baseDemands = [];

            foreach ($this->resultDemands($result) as $demand) {
                $allocationMap = [];

                foreach ($demand['allocations'] as $allocation) {
                    $allocationMap[(int) $allocation['source_warehouse_id']] = (string) $allocation['quantity'];
                }

                $baseDemands[] = [
                    'target_warehouse_id' => (int) $demand['target_warehouse_id'],
                    'item_id' => (int) $demand['item_id'],
                    'to_location_id' => $demand['to_location_id'] === null ? null : (int) $demand['to_location_id'],
                    'requested_quantity' => (string) $demand['requested_quantity'],
                    'candidate_sources' => $demand['candidate_sources'] ?? [],
                    'allocation_map' => $allocationMap,
                ];
            }

            $freshResult = $this->materializePlanFromAllocations($actor, $baseDemands, $policy);
            $freshResult['strategy_version_id'] = $locked->strategy_version_id;
            $warehouseQuantities = $this->warehouseQuantities($freshResult);

            foreach (array_keys($warehouseQuantities) as $warehouseId) {
                $warehouseId = (int) $warehouseId;
                WarehouseAccess::assert($actor, $warehouseId);

                if ($actor->is_agent) {
                    $this->authorizations->assertAuthorized(
                        $actor,
                        $warehouseId,
                        'create_transfer',
                        $warehouseQuantities[$warehouseId],
                    );
                }
            }

            $transferLines = $this->transferLinesFromResult($freshResult);

            if ($transferLines === []) {
                throw new BusinessRuleException('计划没有可执行的调拨明细');
            }

            foreach ($transferLines as $groupKey => $group) {
                $document = $this->documents->create($actor, [
                    'doc_type' => 'transfer',
                    'warehouse_id' => $group['source_warehouse_id'],
                    'target_warehouse_id' => $group['target_warehouse_id'],
                    'remark' => '由跨仓调度计划 '.$locked->plan_no.' 生成',
                    'lines' => $group['lines'],
                ]);
                TransferPlanDocument::query()->create([
                    'transfer_plan_id' => $locked->getKey(),
                    'document_id' => $document->getKey(),
                ]);
            }

            $locked->update([
                'status' => TransferPlanStatus::Confirmed,
                'result' => $freshResult,
                'confirmed_by' => $actor->getKey(),
                'confirmed_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * @param  list<array{target_warehouse_id:int,item_id:int,quantity:string,to_location_id:int|null}>  $demands
     * @return array<string, mixed>
     */
    private function computePlan(User $actor, array $demands, TransferPlanPolicyVersion $policy): array
    {
        $items = [];
        $warehouses = Warehouse::query()->orderBy('id')->get()->keyBy('id');
        $itemIds = array_values(array_unique(array_map(static fn (array $demand): int => $demand['item_id'], $demands)));
        $targetIds = array_values(array_unique(array_map(static fn (array $demand): int => $demand['target_warehouse_id'], $demands)));

        foreach (Item::query()->whereIn('id', $itemIds)->get() as $item) {
            $items[(int) $item->getKey()] = $item;
        }

        $allowedWarehouseIds = $actor->allowedWarehouseIds();
        $targetLocations = Location::query()
            ->whereIn('warehouse_id', $targetIds)
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id')
            ->get();
        $routeMap = [];

        foreach (TransferRoute::query()->whereIn('target_warehouse_id', $targetIds)->get() as $route) {
            $routeMap[(int) $route->target_warehouse_id][(int) $route->source_warehouse_id] = $route;
        }

        /** @var array<string, array<string, mixed>> $pools */
        $pools = [];
        $rules = $policy->rules;
        $maxSources = is_int($rules['max_sources_per_item'] ?? null) ? $rules['max_sources_per_item'] : null;
        $demandResults = [];
        $usedStrategyVersionId = null;
        $strategyFallbackReasons = [];

        foreach ($demands as $demand) {
            $targetId = (int) $demand['target_warehouse_id'];
            $itemId = (int) $demand['item_id'];
            WarehouseAccess::assert($actor, $targetId);
            $targetWarehouse = $warehouses->get($targetId);
            $item = $items[$itemId] ?? null;
            $requested = $demand['quantity'];
            $shortageReasons = [];
            $allocations = [];
            $candidateSources = [];
            $toLocationId = null;
            $inTransitInbound = '0.000';

            if (! $targetWarehouse instanceof Warehouse || ! $targetWarehouse->is_active) {
                $shortageReasons[] = '目标仓库不存在或已停用';
            } elseif (! $item instanceof Item || ! $item->is_active) {
                $shortageReasons[] = '商品不存在或已停用';
            } else {
                $toLocationId = $this->resolveTargetLocationId($demand['to_location_id'], $targetLocations, $targetId);

                if ($toLocationId === null) {
                    $shortageReasons[] = '目标仓入库库位无效或已停用';
                }

                $inTransitInbound = $this->inTransitInboundQuantity($targetId, $itemId);
                $effectiveNeed = Quantity::sub($requested, $inTransitInbound);

                if (Quantity::isNegative($effectiveNeed)) {
                    $effectiveNeed = '0.000';
                }

                $eligible = [];

                foreach ($warehouses as $sourceWarehouse) {
                    $sourceId = (int) $sourceWarehouse->getKey();

                    if ($sourceId === $targetId) {
                        continue;
                    }

                    $route = $routeMap[$targetId][$sourceId] ?? null;
                    $candidate = [
                        'source_warehouse_id' => $sourceId,
                        'eligible' => false,
                        'reason' => null,
                        'on_hand_quantity' => null,
                        'active_reserved_quantity' => null,
                        'in_transit_outbound_quantity' => null,
                        'safety_stock_quantity' => null,
                        'available_quantity' => null,
                        'distance_km' => $route?->distance_km,
                        'cost_per_unit' => $route?->cost_per_unit,
                        'score' => null,
                    ];

                    if (! $sourceWarehouse->is_active) {
                        $candidate['reason'] = '来源仓已停用';
                    } elseif ($allowedWarehouseIds !== null && ! in_array($sourceId, $allowedWarehouseIds, true)) {
                        $candidate['reason'] = '来源仓未授权';
                    } elseif (! $route instanceof TransferRoute || ! $route->is_active) {
                        $candidate['reason'] = '未配置有效跨仓路线';
                    } else {
                        $poolKey = $this->ensurePool($sourceId, $itemId, $pools);
                        $pool = $pools[$poolKey];
                        $available = $pool['available_remaining_quantity'];
                        $candidate['on_hand_quantity'] = $pool['on_hand_quantity'];
                        $candidate['active_reserved_quantity'] = $pool['active_reserved_quantity'];
                        $candidate['in_transit_outbound_quantity'] = $pool['in_transit_outbound_quantity'];
                        $candidate['safety_stock_quantity'] = $pool['safety_stock_quantity'];
                        $candidate['available_quantity'] = $available;

                        if (! Quantity::isPositive($available)) {
                            $candidate['reason'] = '来源仓无可用库存（已扣除有效预占与安全库存）';
                        } else {
                            $candidate['eligible'] = true;
                            $candidate['score'] = $this->routeScore($route, $rules);
                            $eligible[] = ['source_warehouse_id' => $sourceId, 'route' => $route, 'score' => $candidate['score']];
                        }
                    }

                    $candidateSources[] = $candidate;
                }

                usort($candidateSources, function (array $left, array $right): int {
                    if ($left['eligible'] !== $right['eligible']) {
                        return $left['eligible'] ? -1 : 1;
                    }

                    if ($left['eligible']) {
                        $scoreCompare = Quantity::compare((string) $left['score'], (string) $right['score']);

                        if ($scoreCompare !== 0) {
                            return $scoreCompare;
                        }

                        $costCompare = Quantity::compare((string) $left['cost_per_unit'], (string) $right['cost_per_unit']);

                        if ($costCompare !== 0) {
                            return $costCompare;
                        }

                        $distanceCompare = Quantity::compare((string) $left['distance_km'], (string) $right['distance_km']);

                        if ($distanceCompare !== 0) {
                            return $distanceCompare;
                        }
                    }

                    return $left['source_warehouse_id'] <=> $right['source_warehouse_id'];
                });

                usort($eligible, function (array $left, array $right): int {
                    $scoreCompare = Quantity::compare((string) $left['score'], (string) $right['score']);

                    if ($scoreCompare !== 0) {
                        return $scoreCompare;
                    }

                    $costCompare = Quantity::compare((string) $left['route']->cost_per_unit, (string) $right['route']->cost_per_unit);

                    if ($costCompare !== 0) {
                        return $costCompare;
                    }

                    $distanceCompare = Quantity::compare((string) $left['route']->distance_km, (string) $right['route']->distance_km);

                    if ($distanceCompare !== 0) {
                        return $distanceCompare;
                    }

                    return $left['source_warehouse_id'] <=> $right['source_warehouse_id'];
                });

                $customCandidates = [];

                foreach ($candidateSources as $candidateSource) {
                    if (! $candidateSource['eligible']) {
                        continue;
                    }

                    $customCandidates[] = [
                        'source_warehouse_id' => (int) $candidateSource['source_warehouse_id'],
                        'on_hand_quantity' => $candidateSource['on_hand_quantity'],
                        'active_reserved_quantity' => $candidateSource['active_reserved_quantity'],
                        'in_transit_outbound_quantity' => $candidateSource['in_transit_outbound_quantity'],
                        'safety_stock_quantity' => $candidateSource['safety_stock_quantity'],
                        'available_quantity' => $candidateSource['available_quantity'],
                        'distance_km' => $candidateSource['distance_km'],
                        'cost_per_unit' => $candidateSource['cost_per_unit'],
                        'score' => $candidateSource['score'],
                        'eligible' => true,
                    ];
                }

                $decision = $this->strategies->runtimeDecision(StrategyType::CrossWarehousePlanning, [
                    'target_warehouse_id' => $targetId,
                    'item_id' => $itemId,
                    'requested_quantity' => $requested,
                    'policy_version_id' => $policy->getKey(),
                ], $customCandidates);

                if ($decision['strategy_version_id'] !== null) {
                    $usedStrategyVersionId ??= (int) $decision['strategy_version_id'];
                }

                if ($decision['fallback_reason'] !== null) {
                    $strategyFallbackReasons[] = (string) $decision['fallback_reason'];
                }

                $eligible = [];

                foreach ($decision['selected'] as $selected) {
                    $candidate = $customCandidates[$selected['index']];
                    $sourceId = (int) $candidate['source_warehouse_id'];
                    $route = $routeMap[$targetId][$sourceId] ?? null;

                    if (! $route instanceof TransferRoute) {
                        continue;
                    }

                    $eligible[] = [
                        'source_warehouse_id' => $sourceId,
                        'route' => $route,
                        'score' => $candidate['score'],
                    ];
                }

                $customExcluded = [];

                foreach ($decision['excluded'] as $excludedItem) {
                    $sourceId = (int) $customCandidates[$excludedItem['index']]['source_warehouse_id'];
                    $customExcluded[$sourceId] = '自定义策略：'.$excludedItem['reason'];
                }

                foreach ($candidateSources as &$candidateSource) {
                    if (isset($customExcluded[$candidateSource['source_warehouse_id']])) {
                        $candidateSource['eligible'] = false;
                        $candidateSource['reason'] = $customExcluded[$candidateSource['source_warehouse_id']];
                    }
                }

                unset($candidateSource);

                if ($toLocationId !== null) {
                    $remainingNeed = $effectiveNeed;
                    $usedSources = 0;
                    $limitReached = false;

                    foreach ($eligible as $candidate) {
                        if (! Quantity::isPositive($remainingNeed)) {
                            break;
                        }

                        if ($maxSources !== null && $usedSources >= $maxSources) {
                            $limitReached = true;

                            break;
                        }

                        $sourceId = (int) $candidate['source_warehouse_id'];
                        $poolKey = $sourceId.'|'.$itemId;
                        $available = $pools[$poolKey]['available_remaining_quantity'];

                        if (! Quantity::isPositive($available)) {
                            continue;
                        }

                        $take = Quantity::compare($available, $remainingNeed) <= 0 ? $available : $remainingNeed;
                        $stockAllocations = $this->drawFromPool($pools[$poolKey], $take, $toLocationId);
                        $route = $candidate['route'];
                        $allocations[] = [
                            'source_warehouse_id' => $sourceId,
                            'quantity' => $take,
                            'distance_km' => (string) $route->distance_km,
                            'cost_per_unit' => (string) $route->cost_per_unit,
                            'estimated_transfer_cost' => bcmul(
                                Quantity::normalize((string) $route->cost_per_unit),
                                Quantity::normalize($take),
                                3,
                            ),
                            'score' => (string) $candidate['score'],
                            'stock_allocations' => $stockAllocations,
                        ];
                        $remainingNeed = Quantity::sub($remainingNeed, $take);
                        $usedSources++;
                    }

                    if (Quantity::isPositive($remainingNeed)) {
                        $shortageReasons[] = '来源仓可调拨量不足';

                        if ($limitReached) {
                            $shortageReasons[] = '达到规则限制的最大来源仓数量';
                        }
                    }
                }
            }

            $planned = '0.000';

            foreach ($allocations as $allocation) {
                $planned = Quantity::add($planned, (string) $allocation['quantity']);
            }

            $satisfied = Quantity::add($inTransitInbound, $planned);

            if (Quantity::compare($satisfied, $requested) > 0) {
                $satisfied = $requested;
            }

            $shortage = Quantity::sub($requested, $satisfied);
            $demandResults[] = [
                'target_warehouse_id' => $targetId,
                'item_id' => $itemId,
                'to_location_id' => $toLocationId,
                'requested_quantity' => $requested,
                'in_transit_inbound_quantity' => $inTransitInbound,
                'planned_quantity' => $planned,
                'satisfied_quantity' => $satisfied,
                'shortage_quantity' => $shortage,
                'allocations' => $allocations,
                'candidate_sources' => $candidateSources,
                'shortage_reasons' => $shortageReasons,
            ];
        }

        return [
            'policy_version_id' => $policy->getKey(),
            'policy_version' => $policy->version,
            'policy_rules' => $policy->rules,
            'demands' => $demandResults,
            'summary' => $this->summarize($demandResults),
            'notes' => '来源仓可调拨量 = 启用库位账面库存 - 有效预占 - 安全库存；在途调拨出库已从来源仓账面扣减，不重复扣减；目标仓在途入库计入已有供给。',
            'strategy_version_id' => $usedStrategyVersionId,
            'strategy_used_default' => $usedStrategyVersionId === null,
            'strategy_fallback_reasons' => array_values(array_unique($strategyFallbackReasons)),
        ];
    }

    /**
     * 用于人工调整与确认前重校验：按给定来源分配重新校验并物化计划。
     *
     * @param  list<array<string, mixed>>  $baseDemands
     * @return array<string, mixed>
     */
    private function materializePlanFromAllocations(
        User $actor,
        array $baseDemands,
        TransferPlanPolicyVersion $policy,
    ): array {
        $items = [];
        $itemIds = array_values(array_unique(array_map(
            static fn (array $demand): int => (int) $demand['item_id'],
            $baseDemands,
        )));
        $targetIds = array_values(array_unique(array_map(
            static fn (array $demand): int => (int) $demand['target_warehouse_id'],
            $baseDemands,
        )));

        foreach (Item::query()->whereIn('id', $itemIds)->get() as $item) {
            $items[(int) $item->getKey()] = $item;
        }

        $warehouses = Warehouse::query()->orderBy('id')->get()->keyBy('id');
        $targetLocations = Location::query()
            ->whereIn('warehouse_id', $targetIds)
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id')
            ->get();
        $routeMap = [];

        foreach (TransferRoute::query()->whereIn('target_warehouse_id', $targetIds)->get() as $route) {
            $routeMap[(int) $route->target_warehouse_id][(int) $route->source_warehouse_id] = $route;
        }

        /** @var array<string, array<string, mixed>> $pools */
        $pools = [];
        $rules = $policy->rules;
        $demandResults = [];

        usort($baseDemands, static fn (array $left, array $right): int => [
            (int) $left['target_warehouse_id'],
            (int) $left['item_id'],
        ] <=> [
            (int) $right['target_warehouse_id'],
            (int) $right['item_id'],
        ]);

        foreach ($baseDemands as $demand) {
            $targetId = (int) $demand['target_warehouse_id'];
            $itemId = (int) $demand['item_id'];
            WarehouseAccess::assert($actor, $targetId);
            $targetWarehouse = $warehouses->get($targetId);
            $item = $items[$itemId] ?? null;

            if (! $targetWarehouse instanceof Warehouse || ! $targetWarehouse->is_active) {
                throw new BusinessRuleException('目标仓库不存在或已停用，计划无法通过校验');
            }

            if (! $item instanceof Item || ! $item->is_active) {
                throw new BusinessRuleException('商品不存在或已停用，计划无法通过校验');
            }

            $toLocationId = $this->resolveTargetLocationId(
                isset($demand['to_location_id']) ? (int) $demand['to_location_id'] : null,
                $targetLocations,
                $targetId,
            );

            if ($toLocationId === null) {
                throw new BusinessRuleException('目标仓入库库位无效或已停用，计划无法通过校验');
            }

            $requested = Quantity::normalize((string) $demand['requested_quantity']);
            $allocationMap = is_array($demand['allocation_map'] ?? null) ? $demand['allocation_map'] : [];
            ksort($allocationMap);
            $planned = '0.000';

            foreach ($allocationMap as $sourceId => $quantity) {
                $planned = Quantity::add($planned, Quantity::normalize((string) $quantity));
            }

            if (Quantity::compare($planned, $requested) > 0) {
                throw new BusinessRuleException('调整后分配数量不能超过需求数量');
            }

            $allocations = [];

            foreach ($allocationMap as $sourceId => $quantity) {
                $sourceId = (int) $sourceId;
                $quantity = Quantity::normalize((string) $quantity);

                if (! Quantity::isPositive($quantity)) {
                    continue;
                }

                if ($sourceId === $targetId) {
                    throw new BusinessRuleException('来源仓不能与目标仓相同');
                }

                WarehouseAccess::assert($actor, $sourceId);
                $sourceWarehouse = $warehouses->get($sourceId);

                if (! $sourceWarehouse instanceof Warehouse || ! $sourceWarehouse->is_active) {
                    throw new BusinessRuleException('来源仓 '.$sourceId.' 不存在或已停用');
                }

                $route = $routeMap[$targetId][$sourceId] ?? null;

                if (! $route instanceof TransferRoute || ! $route->is_active) {
                    throw new BusinessRuleException('来源仓 '.$sourceId.' 未配置有效跨仓路线');
                }

                $poolKey = $this->ensurePool($sourceId, $itemId, $pools);
                $available = $pools[$poolKey]['available_remaining_quantity'];

                if (Quantity::compare($quantity, $available) > 0) {
                    throw new BusinessRuleException('来源仓 '.$sourceId.' 可调拨量不足，调整后数量超过可用量');
                }

                $stockAllocations = $this->drawFromPool($pools[$poolKey], $quantity, $toLocationId);
                $allocations[] = [
                    'source_warehouse_id' => $sourceId,
                    'quantity' => $quantity,
                    'distance_km' => (string) $route->distance_km,
                    'cost_per_unit' => (string) $route->cost_per_unit,
                    'estimated_transfer_cost' => bcmul(
                        Quantity::normalize((string) $route->cost_per_unit),
                        Quantity::normalize($quantity),
                        3,
                    ),
                    'score' => $this->routeScore($route, $rules),
                    'stock_allocations' => $stockAllocations,
                ];
            }

            $inTransitInbound = $this->inTransitInboundQuantity($targetId, $itemId);
            $satisfied = Quantity::add($inTransitInbound, $planned);

            if (Quantity::compare($satisfied, $requested) > 0) {
                $satisfied = $requested;
            }

            $shortage = Quantity::sub($requested, $satisfied);
            $demandResults[] = [
                'target_warehouse_id' => $targetId,
                'item_id' => $itemId,
                'to_location_id' => $toLocationId,
                'requested_quantity' => $requested,
                'in_transit_inbound_quantity' => $inTransitInbound,
                'planned_quantity' => $planned,
                'satisfied_quantity' => $satisfied,
                'shortage_quantity' => $shortage,
                'allocations' => $allocations,
                'candidate_sources' => is_array($demand['candidate_sources'] ?? null)
                    ? $demand['candidate_sources']
                    : [],
                'shortage_reasons' => Quantity::isPositive($shortage)
                    ? ['人工调整后未满足全部需求']
                    : [],
            ];
        }

        return [
            'policy_version_id' => $policy->getKey(),
            'policy_version' => $policy->version,
            'policy_rules' => $policy->rules,
            'demands' => $demandResults,
            'summary' => $this->summarize($demandResults),
            'notes' => '来源仓可调拨量 = 启用库位账面库存 - 有效预占 - 安全库存；在途调拨出库已从来源仓账面扣减，不重复扣减；目标仓在途入库计入已有供给。',
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $pools
     */
    private function ensurePool(int $warehouseId, int $itemId, array &$pools): string
    {
        $poolKey = $warehouseId.'|'.$itemId;

        if (isset($pools[$poolKey])) {
            return $poolKey;
        }

        $balances = StockBalance::query()
            ->with(['location', 'lot'])
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->where('quantity', '>', 0)
            ->orderBy('id')
            ->get();
        $reservations = StockReservation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->get(['location_id', 'lot_id', 'quantity']);
        $reservedByDimension = [];

        foreach ($reservations as $reservation) {
            $dimension = $reservation->location_id.'|'.$reservation->lot_id;
            $reservedByDimension[$dimension] = Quantity::add(
                $reservedByDimension[$dimension] ?? '0.000',
                (string) $reservation->quantity,
            );
        }

        $onHand = '0.000';
        $reservedTotal = '0.000';
        $rows = [];

        foreach ($balances as $balance) {
            $location = $balance->location;

            if (! $location instanceof Location || ! $location->is_active) {
                continue;
            }

            $quantity = Quantity::normalize((string) $balance->quantity);

            if (! Quantity::isPositive($quantity)) {
                continue;
            }

            $dimension = $balance->location_id.'|'.$balance->lot_id;
            $reserved = $reservedByDimension[$dimension] ?? '0.000';
            $reservedApplied = Quantity::compare($reserved, $quantity) <= 0 ? $reserved : $quantity;
            $usable = Quantity::sub($quantity, $reservedApplied);
            $onHand = Quantity::add($onHand, $quantity);
            $reservedTotal = Quantity::add($reservedTotal, $reservedApplied);

            if (Quantity::isPositive($usable)) {
                $rows[] = [
                    'balance_id' => (int) $balance->getKey(),
                    'location_id' => (int) $balance->location_id,
                    'lot_id' => (int) $balance->lot_id,
                    'expiry_date' => $balance->lot?->expiry_date?->format('Y-m-d'),
                    'remaining' => $usable,
                ];
            }
        }

        usort($rows, static function (array $left, array $right): int {
            return [
                $left['expiry_date'] ?? '9999-12-31',
                $left['lot_id'],
                $left['location_id'],
                $left['balance_id'],
            ] <=> [
                $right['expiry_date'] ?? '9999-12-31',
                $right['lot_id'],
                $right['location_id'],
                $right['balance_id'],
            ];
        });

        $totalUsable = '0.000';

        foreach ($rows as $row) {
            $totalUsable = Quantity::add($totalUsable, $row['remaining']);
        }

        $safety = SafetyStock::query()
            ->where('warehouse_id', $warehouseId)
            ->where('item_id', $itemId)
            ->value('quantity');
        $safetyQuantity = $safety === null ? '0.000' : Quantity::normalize((string) $safety);
        $available = Quantity::sub($totalUsable, $safetyQuantity);

        if (Quantity::isNegative($available)) {
            $available = '0.000';
        }

        $pools[$poolKey] = [
            'warehouse_id' => $warehouseId,
            'item_id' => $itemId,
            'on_hand_quantity' => $onHand,
            'active_reserved_quantity' => $reservedTotal,
            'in_transit_outbound_quantity' => $this->inTransitOutboundQuantity($warehouseId, $itemId),
            'safety_stock_quantity' => $safetyQuantity,
            'total_usable_quantity' => $totalUsable,
            'available_quantity' => $available,
            'remaining_usable_quantity' => $totalUsable,
            'available_remaining_quantity' => $available,
            'rows' => $rows,
        ];

        return $poolKey;
    }

    /**
     * @param  array<string, mixed>  $pool
     * @return list<array{source_location_id: int, lot_id: int, quantity: string, to_location_id: int}>
     */
    private function drawFromPool(array &$pool, string $quantity, int $toLocationId): array
    {
        $left = $quantity;
        $stockAllocations = [];

        foreach ($pool['rows'] as &$row) {
            if (! Quantity::isPositive($left)) {
                break;
            }

            if (! Quantity::isPositive((string) $row['remaining'])) {
                continue;
            }

            $take = Quantity::compare((string) $row['remaining'], $left) <= 0 ? (string) $row['remaining'] : $left;
            $row['remaining'] = Quantity::sub((string) $row['remaining'], $take);
            $left = Quantity::sub($left, $take);
            $stockAllocations[] = [
                'source_location_id' => (int) $row['location_id'],
                'lot_id' => (int) $row['lot_id'],
                'quantity' => $take,
                'to_location_id' => $toLocationId,
            ];
        }

        unset($row);

        if (Quantity::isPositive($left)) {
            throw new BusinessRuleException('来源仓可调拨量不足');
        }

        $pool['remaining_usable_quantity'] = Quantity::sub((string) $pool['remaining_usable_quantity'], $quantity);
        $pool['available_remaining_quantity'] = Quantity::sub((string) $pool['available_remaining_quantity'], $quantity);

        return $stockAllocations;
    }

    /**
     * @param  Collection<int, Location>  $targetLocations
     */
    private function resolveTargetLocationId(?int $rawId, Collection $targetLocations, int $targetId): ?int
    {
        foreach ($targetLocations as $location) {
            if ((int) $location->warehouse_id !== $targetId) {
                continue;
            }

            if ($rawId === null || (int) $location->getKey() === $rawId) {
                return (int) $location->getKey();
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function routeScore(TransferRoute $route, array $rules): string
    {
        $costWeight = is_string($rules['cost_weight'] ?? null) ? $rules['cost_weight'] : '1.000';
        $distanceWeight = is_string($rules['distance_weight'] ?? null) ? $rules['distance_weight'] : '1.000';

        return Quantity::add(
            bcmul(Quantity::normalize((string) $route->cost_per_unit), Quantity::normalize($costWeight), 3),
            bcmul(Quantity::normalize((string) $route->distance_km), Quantity::normalize($distanceWeight), 3),
        );
    }

    private function inTransitInboundQuantity(int $targetWarehouseId, int $itemId): string
    {
        $transferIds = Document::query()
            ->where('doc_type', 'transfer')
            ->where('status', 'approved')
            ->where('target_warehouse_id', $targetWarehouseId)
            ->whereHas('generatedDocuments', fn ($query) => $query->where('doc_type', 'outbound')->where('status', 'approved'))
            ->whereHas('generatedDocuments', fn ($query) => $query->where('doc_type', 'inbound')->where('status', 'draft'))
            ->pluck('id');

        if ($transferIds->isEmpty()) {
            return '0.000';
        }

        $inboundIds = Document::query()
            ->where('doc_type', 'inbound')
            ->where('status', 'draft')
            ->where('warehouse_id', $targetWarehouseId)
            ->whereIn('source_document_id', $transferIds)
            ->pluck('id');

        if ($inboundIds->isEmpty()) {
            return '0.000';
        }

        return Quantity::normalize((string) DocumentLine::query()
            ->whereIn('document_id', $inboundIds)
            ->where('item_id', $itemId)
            ->sum('quantity'));
    }

    private function inTransitOutboundQuantity(int $sourceWarehouseId, int $itemId): string
    {
        $transferIds = Document::query()
            ->where('doc_type', 'transfer')
            ->where('status', 'approved')
            ->where('warehouse_id', $sourceWarehouseId)
            ->whereHas('generatedDocuments', fn ($query) => $query->where('doc_type', 'outbound')->where('status', 'approved'))
            ->whereHas('generatedDocuments', fn ($query) => $query->where('doc_type', 'inbound')->where('status', 'draft'))
            ->pluck('id');

        if ($transferIds->isEmpty()) {
            return '0.000';
        }

        $outboundIds = Document::query()
            ->where('doc_type', 'outbound')
            ->where('status', 'approved')
            ->where('warehouse_id', $sourceWarehouseId)
            ->whereIn('source_document_id', $transferIds)
            ->pluck('id');

        if ($outboundIds->isEmpty()) {
            return '0.000';
        }

        return Quantity::normalize((string) DocumentLine::query()
            ->whereIn('document_id', $outboundIds)
            ->where('item_id', $itemId)
            ->sum('quantity'));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private function resultDemands(array $result): array
    {
        $demands = $result['demands'] ?? [];

        if (! is_array($demands)) {
            return [];
        }

        return array_values(array_filter($demands, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, string>
     */
    private function warehouseQuantities(array $result): array
    {
        $quantities = [];

        foreach ($this->resultDemands($result) as $demand) {
            $allocations = is_array($demand['allocations'] ?? null) ? $demand['allocations'] : [];

            foreach ($allocations as $allocation) {
                if (! is_array($allocation)) {
                    continue;
                }

                $quantity = Quantity::normalize((string) ($allocation['quantity'] ?? '0'));
                $sourceId = (int) ($allocation['source_warehouse_id'] ?? 0);
                $targetId = (int) ($demand['target_warehouse_id'] ?? 0);
                $quantities[$sourceId] = Quantity::add($quantities[$sourceId] ?? '0.000', $quantity);
                $quantities[$targetId] = Quantity::add($quantities[$targetId] ?? '0.000', $quantity);
            }
        }

        return $quantities;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, array{source_warehouse_id: int, target_warehouse_id: int, lines: list<array<string, mixed>>}>
     */
    private function transferLinesFromResult(array $result): array
    {
        $groups = [];

        foreach ($this->resultDemands($result) as $demand) {
            $targetId = (int) ($demand['target_warehouse_id'] ?? 0);
            $itemId = (int) ($demand['item_id'] ?? 0);
            $allocations = is_array($demand['allocations'] ?? null) ? $demand['allocations'] : [];

            foreach ($allocations as $allocation) {
                if (! is_array($allocation)) {
                    continue;
                }

                $sourceId = (int) ($allocation['source_warehouse_id'] ?? 0);
                $stockAllocations = is_array($allocation['stock_allocations'] ?? null) ? $allocation['stock_allocations'] : [];
                $groupKey = $sourceId.'|'.$targetId;

                foreach ($stockAllocations as $stockAllocation) {
                    if (! is_array($stockAllocation)) {
                        continue;
                    }

                    $lineKey = implode('|', [
                        $itemId,
                        (int) ($stockAllocation['lot_id'] ?? 0),
                        (int) ($stockAllocation['source_location_id'] ?? 0),
                        (int) ($stockAllocation['to_location_id'] ?? 0),
                    ]);
                    $groups[$groupKey]['source_warehouse_id'] = $sourceId;
                    $groups[$groupKey]['target_warehouse_id'] = $targetId;
                    $existing = $groups[$groupKey]['lines'][$lineKey] ?? null;
                    $quantity = Quantity::normalize((string) ($stockAllocation['quantity'] ?? '0'));
                    $groups[$groupKey]['lines'][$lineKey] = [
                        'item_id' => $itemId,
                        'lot_id' => (int) ($stockAllocation['lot_id'] ?? 0),
                        'location_id' => (int) ($stockAllocation['source_location_id'] ?? 0),
                        'to_location_id' => (int) ($stockAllocation['to_location_id'] ?? 0),
                        'quantity' => $existing === null
                            ? $quantity
                            : Quantity::add((string) $existing['quantity'], $quantity),
                    ];
                }
            }
        }

        ksort($groups);
        $resultGroups = [];

        foreach ($groups as $groupKey => $group) {
            $lines = array_values($group['lines']);
            usort($lines, static fn (array $left, array $right): int => [
                $left['item_id'],
                $left['lot_id'],
                $left['location_id'],
                $left['to_location_id'],
            ] <=> [
                $right['item_id'],
                $right['lot_id'],
                $right['location_id'],
                $right['to_location_id'],
            ]);
            $resultGroups[(string) $groupKey] = [
                'source_warehouse_id' => (int) $group['source_warehouse_id'],
                'target_warehouse_id' => (int) $group['target_warehouse_id'],
                'lines' => $lines,
            ];
        }

        return $resultGroups;
    }

    /**
     * @param  list<array<string, mixed>>  $demandResults
     * @return array<string, string>
     */
    private function summarize(array $demandResults): array
    {
        $summary = [
            'requested_quantity' => '0.000',
            'in_transit_inbound_quantity' => '0.000',
            'planned_quantity' => '0.000',
            'satisfied_quantity' => '0.000',
            'shortage_quantity' => '0.000',
        ];

        foreach ($demandResults as $demand) {
            foreach (array_keys($summary) as $field) {
                $summary[$field] = Quantity::add(
                    $summary[$field],
                    Quantity::normalize((string) ($demand[$field] ?? '0')),
                );
            }
        }

        return $summary;
    }

    /**
     * @param  list<array{target_warehouse_id:int,item_id:int,quantity:string,to_location_id:int|null}>  $demands
     */
    private function requestHash(array $demands, ?int $requestedPolicyId, ?string $remark): string
    {
        return hash('sha256', json_encode([
            'demands' => $demands,
            'policy_version_id' => $requestedPolicyId,
            'remark' => $remark,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertSameCreateRequest(TransferPlan $existing, User $actor, string $requestHash): void
    {
        if ($existing->created_by !== $actor->getKey() || $existing->request_hash !== $requestHash) {
            throw new BusinessRuleException('幂等键已用于不同的跨仓计划请求');
        }
    }

    /**
     * @return list<array{target_warehouse_id:int,item_id:int,quantity:string,to_location_id:int|null}>
     */
    private function normalizeDemands(mixed $rawDemands): array
    {
        if (! is_array($rawDemands) || $rawDemands === []) {
            throw new BusinessRuleException('至少需要一条跨仓需求');
        }

        $demands = [];
        $seen = [];

        foreach ($rawDemands as $raw) {
            if (! is_array($raw)) {
                throw new BusinessRuleException('跨仓需求格式无效');
            }

            $targetId = (int) ($raw['target_warehouse_id'] ?? 0);
            $itemId = (int) ($raw['item_id'] ?? 0);

            if ($targetId <= 0 || $itemId <= 0) {
                throw new BusinessRuleException('需求必须指定目标仓库与商品');
            }

            if (! isset($raw['quantity']) || ! is_numeric((string) $raw['quantity'])) {
                throw new BusinessRuleException('需求数量必须大于 0');
            }

            $quantity = Quantity::normalize((string) $raw['quantity']);

            if (! Quantity::isPositive($quantity)) {
                throw new BusinessRuleException('需求数量必须大于 0');
            }

            $key = $targetId.'|'.$itemId;

            if (isset($seen[$key])) {
                throw new BusinessRuleException('同一目标仓与商品只能提交一条需求');
            }

            $seen[$key] = true;
            $demands[] = [
                'target_warehouse_id' => $targetId,
                'item_id' => $itemId,
                'quantity' => $quantity,
                'to_location_id' => isset($raw['to_location_id']) ? (int) $raw['to_location_id'] : null,
            ];
        }

        usort($demands, static fn (array $left, array $right): int => [
            $left['target_warehouse_id'],
            $left['item_id'],
        ] <=> [
            $right['target_warehouse_id'],
            $right['item_id'],
        ]);

        return $demands;
    }

    private function assertPermission(User $actor, string $permission): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }
}
