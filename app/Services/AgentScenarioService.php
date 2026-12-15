<?php

namespace App\Services;

use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Models\Item;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Agent 建议的只读场景上下文：按场景调用既有应用服务，输出脱敏候选、
 * 确定性规则基线与策略/规则版本信息；不执行任何业务写入。
 */
class AgentScenarioService
{
    public function __construct(
        private readonly LocationRecommendationService $locations,
        private readonly CustomStrategyService $strategies,
        private readonly InboundTaskService $inboundTasks,
        private readonly OutboundWaveService $waves,
        private readonly TransferPlanService $transfers,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    public function context(User $actor, StrategyType $scenario, int $warehouseId, array $parameters): array
    {
        if (! $actor->hasPermission('agent.decision.run')) {
            throw new AuthorizationException('没有权限触发 Agent 建议');
        }

        WarehouseAccess::assert($actor, $warehouseId);
        $warehouse = Warehouse::query()->find($warehouseId);

        if (! $warehouse instanceof Warehouse || ! $warehouse->is_active) {
            throw new BusinessRuleException('仓库不存在或已停用');
        }

        $built = match ($scenario) {
            StrategyType::Recommendation => $this->recommendationContext($actor, $warehouseId, $parameters),
            StrategyType::InboundAggregation => $this->inboundContext($actor, $warehouseId, $parameters),
            StrategyType::OutboundWave => $this->waveContext($actor, $warehouseId, $parameters),
            StrategyType::CrossWarehousePlanning => $this->transferContext($actor, $warehouseId, $parameters),
        };

        $maxCandidates = max(1, min(200, (int) config('agent.max_candidates', 50)));
        $truncated = count($built['candidates']) > $maxCandidates;

        if ($truncated) {
            $built['candidates'] = array_slice($built['candidates'], 0, $maxCandidates);
        }

        if ($truncated) {
            $allowedKeys = array_column($built['candidates'], 'candidate_key');
            $built['baseline']['recommendations'] = array_values(array_filter(
                $built['baseline']['recommendations'],
                static fn (array $recommendation): bool => in_array($recommendation['candidate_key'], $allowedKeys, true),
            ));
            $built['baseline']['data_limits'][] = '候选数量超出单次上限，仅保留前 '.$maxCandidates.' 个候选。';
        }

        $baseline = $built['baseline'];
        $contextHash = hash('sha256', json_encode([
            'scenario' => $scenario->value,
            'warehouse_id' => $warehouseId,
            'parameters' => $built['parameters'],
            'candidates' => $built['candidates'],
            'baseline' => $baseline,
            'strategy_version_id' => $built['strategy_version_id'],
            'legacy_version' => $built['legacy_version'],
        ], JSON_THROW_ON_ERROR));
        $contextSummary = [
            'scenario' => $scenario->value,
            'warehouse_id' => $warehouseId,
            'parameters' => $built['parameters'],
            'candidate_count' => count($built['candidates']),
            'data_sources' => $built['data_sources'],
            'strategy_version_id' => $built['strategy_version_id'],
            'legacy_version' => $built['legacy_version'],
            'baseline_summary' => $baseline['summary'],
            'baseline_recommendation_count' => count($baseline['recommendations']),
            'policy_fallback_reason' => $built['policy_fallback_reason'],
        ];

        return [
            'scenario' => $scenario,
            'warehouse_id' => $warehouseId,
            'parameters' => $built['parameters'],
            'candidates' => $built['candidates'],
            'baseline' => $baseline,
            'context_summary' => $contextSummary,
            'context_hash' => $contextHash,
            'strategy_version_id' => $built['strategy_version_id'],
            'legacy_version' => $built['legacy_version'],
            'data_sources' => $built['data_sources'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function recommendationContext(User $actor, int $warehouseId, array $parameters): array
    {
        $rawMode = $parameters['mode'] ?? 'location_inbound';

        if (! is_string($rawMode)) {
            throw new BusinessRuleException('推荐模式无效，允许 location_inbound、location_outbound、outbound_suggestion');
        }

        $mode = $rawMode;
        $allowedModes = ['location_inbound', 'location_outbound', 'outbound_suggestion'];

        if (! in_array($mode, $allowedModes, true)) {
            throw new BusinessRuleException('推荐模式无效，允许 location_inbound、location_outbound、outbound_suggestion');
        }

        $itemId = $this->optionalIntParameter($parameters, 'item_id', '商品参数无效');
        $rawQuantity = $parameters['quantity'] ?? null;
        $quantity = null;

        if ($rawQuantity !== null && $rawQuantity !== '') {
            if (! is_scalar($rawQuantity) || ! is_numeric((string) $rawQuantity)) {
                throw new BusinessRuleException('请求数量必须大于 0');
            }

            $quantity = Quantity::normalize((string) $rawQuantity);

            if (! Quantity::isPositive($quantity)) {
                throw new BusinessRuleException('请求数量必须大于 0');
            }
        }

        if (in_array($mode, ['location_outbound', 'outbound_suggestion'], true) && $itemId === null) {
            throw new BusinessRuleException('该推荐模式必须指定商品');
        }

        if ($itemId !== null) {
            $item = Item::query()->find($itemId);

            if (! $item instanceof Item || ! $item->is_active) {
                throw new BusinessRuleException('商品不存在或已停用');
            }
        }

        if ($mode === 'location_outbound' && $quantity === null) {
            $quantity = '0.001';
        }

        $this->assertScenarioPermission($actor, StrategyType::Recommendation, $mode);
        $q = isset($parameters['q']) && is_string($parameters['q']) ? trim($parameters['q']) : null;
        $q = $q === '' ? null : $q;
        $normalizedParameters = [
            'mode' => $mode,
            'item_id' => $itemId,
            'quantity' => $quantity,
            'q' => $q,
        ];

        if ($mode === 'outbound_suggestion') {
            return $this->outboundSuggestionContext($warehouseId, $itemId, $quantity, $q, $normalizedParameters);
        }

        $rows = $mode === 'location_outbound'
            ? $this->locations->outbound($warehouseId, (int) $itemId, (string) $quantity)
            : $this->locations->inbound($warehouseId);
        $candidates = [];

        foreach ($rows as $location) {
            $available = $location->getAttribute('available_quantity');
            $candidates[] = [
                'candidate_key' => 'location:'.$location->id,
                'location_id' => (int) $location->id,
                'location_code' => (string) $location->code,
                'zone_id' => $location->zone_id === null ? null : (int) $location->zone_id,
                'available_quantity' => $available === null ? null : Quantity::normalize((string) $available),
                'is_active' => (bool) $location->is_active,
                'item_id' => $itemId,
            ];
        }

        $decision = $this->strategies->runtimeDecision(StrategyType::Recommendation, [
            'warehouse_id' => $warehouseId,
            'mode' => $mode,
            'item_id' => $itemId,
            'requested_quantity' => $quantity,
        ], $candidates);
        $selected = $this->selectedCandidates($candidates, $decision);
        $recommendations = [];

        foreach ($selected as $candidate) {
            $recommendations[] = [
                'candidate_key' => $candidate['candidate_key'],
                'reason' => '库位 '.$candidate['location_code'].' 按当前推荐规则与可用量约束排序',
                'quantity' => null,
            ];
        }

        $dataLimits = [
            '仅基于当前授权仓库的启用库位与已发布规则/策略；不调用外部网络读取业务数据。',
            '模型只可解释和重排给定候选，不直接访问数据库或执行写操作。',
        ];

        if ($decision['fallback_reason'] !== null) {
            $dataLimits[] = '声明式策略执行异常，已回退安全默认：'.$decision['fallback_reason'];
        }

        return [
            'parameters' => $normalizedParameters,
            'candidates' => $selected,
            'baseline' => [
                'summary' => '按当前库位推荐规则生成 '.count($recommendations).' 个库位候选建议。',
                'recommendations' => $recommendations,
                'data_limits' => $dataLimits,
            ],
            'strategy_version_id' => $decision['strategy_version_id'],
            'legacy_version' => null,
            'data_sources' => ['locations', 'stock_balances', 'stock_reservations', 'custom_strategy_versions'],
            'policy_fallback_reason' => $decision['fallback_reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function outboundSuggestionContext(
        int $warehouseId,
        ?int $itemId,
        ?string $quantity,
        ?string $q,
        array $parameters,
    ): array {
        $inboundAt = DB::table('stock_transactions as st')
            ->selectRaw('MIN(st.created_at)')
            ->whereColumn('st.warehouse_id', 'stock_balances.warehouse_id')
            ->whereColumn('st.location_id', 'stock_balances.location_id')
            ->whereColumn('st.item_id', 'stock_balances.item_id')
            ->whereColumn('st.lot_id', 'stock_balances.lot_id')
            ->where('st.quantity_change', '>', 0);
        $query = StockBalance::query()
            ->select('stock_balances.*')
            ->selectSub($inboundAt, 'inbound_at')
            ->join('lots', 'lots.id', '=', 'stock_balances.lot_id')
            ->join('items', 'items.id', '=', 'stock_balances.item_id')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->with(['item', 'lot', 'location'])
            ->where('stock_balances.warehouse_id', $warehouseId)
            ->where('stock_balances.quantity', '>', 0)
            ->orderByRaw('lots.expiry_date is null, lots.expiry_date')
            ->orderBy('inbound_at')
            ->orderBy('stock_balances.id');

        if ($itemId !== null) {
            $query->where('stock_balances.item_id', $itemId);
        }

        if ($q !== null) {
            $keyword = '%'.$q.'%';
            $query->where(fn ($sub) => $sub
                ->where('items.sku', 'like', $keyword)
                ->orWhere('items.name', 'like', $keyword));
        }

        $reserved = StockReservation::query()
            ->selectRaw('warehouse_id, location_id, item_id, lot_id, SUM(quantity) as reserved_quantity')
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->groupBy('warehouse_id', 'location_id', 'item_id', 'lot_id');
        $query->leftJoinSub($reserved, 'active_reservations', function ($join): void {
            $join->on('active_reservations.warehouse_id', '=', 'stock_balances.warehouse_id')
                ->on('active_reservations.location_id', '=', 'stock_balances.location_id')
                ->on('active_reservations.item_id', '=', 'stock_balances.item_id')
                ->on('active_reservations.lot_id', '=', 'stock_balances.lot_id');
        })
            ->where('locations.is_active', true)
            ->whereRaw('stock_balances.quantity > COALESCE(active_reservations.reserved_quantity, 0)')
            ->addSelect(DB::raw('(stock_balances.quantity - COALESCE(active_reservations.reserved_quantity, 0)) as available_quantity'));

        $balances = $query->limit(200)->get();
        $candidates = [];

        foreach ($balances as $balance) {
            $available = Quantity::normalize((string) $balance->getAttribute('available_quantity'));
            $candidates[] = [
                'candidate_key' => 'stock_balance:'.$balance->id,
                'stock_balance_id' => (int) $balance->id,
                'item_id' => (int) $balance->item_id,
                'item_sku' => (string) $balance->item->sku,
                'item_name' => (string) $balance->item->name,
                'lot_id' => (int) $balance->lot_id,
                'lot_no' => (string) $balance->lot->lot_no,
                'expiry_date' => $balance->lot->expiry_date?->toDateString(),
                'location_id' => (int) $balance->location_id,
                'location_code' => (string) $balance->location->code,
                'available_quantity' => $available,
                'inbound_at' => $balance->getAttribute('inbound_at'),
                'is_active' => true,
            ];
        }

        $decision = $this->strategies->runtimeDecision(StrategyType::Recommendation, [
            'warehouse_id' => $warehouseId,
            'mode' => 'outbound_suggestion',
            'item_id' => $itemId,
            'requested_quantity' => $quantity,
        ], $candidates);
        $selected = $this->selectedCandidates($candidates, $decision);
        $remaining = $quantity;
        $recommendations = [];

        foreach ($selected as $candidate) {
            $available = (string) $candidate['available_quantity'];
            $suggested = $remaining === null
                ? $available
                : (Quantity::compare($available, $remaining) <= 0 ? $available : $remaining);

            if ($remaining !== null) {
                $remaining = Quantity::sub($remaining, $suggested);

                if (Quantity::isNegative($remaining)) {
                    $remaining = '0.000';
                }
            }

            $recommendations[] = [
                'candidate_key' => $candidate['candidate_key'],
                'reason' => '批次 '.$candidate['lot_no'].' 在库位 '.$candidate['location_code']
                    .' 可分配 '.$available.'，按当前批次推荐规则优先',
                'quantity' => $suggested,
            ];
        }

        $dataLimits = [
            '可用量=账面库存-有效预占，并排除停用库位；单次最多读取 200 条余额记录。',
            '仅生成建议，不创建预占、出库单或库存流水。',
        ];

        if ($decision['fallback_reason'] !== null) {
            $dataLimits[] = '声明式策略执行异常，已回退安全默认：'.$decision['fallback_reason'];
        }

        return [
            'parameters' => $parameters,
            'candidates' => $selected,
            'baseline' => [
                'summary' => '按当前批次推荐规则生成 '.count($recommendations).' 条出库批次建议'
                    .($remaining === null ? '。' : '，预计剩余缺口 '.$remaining.'。'),
                'recommendations' => $recommendations,
                'data_limits' => $dataLimits,
            ],
            'strategy_version_id' => $decision['strategy_version_id'],
            'legacy_version' => null,
            'data_sources' => ['stock_balances', 'stock_reservations', 'lots', 'locations', 'items', 'custom_strategy_versions'],
            'policy_fallback_reason' => $decision['fallback_reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function inboundContext(User $actor, int $warehouseId, array $parameters): array
    {
        $this->assertScenarioPermission($actor, StrategyType::InboundAggregation, null);
        $ruleVersionId = $this->optionalIntParameter($parameters, 'rule_version_id', '入库规则版本无效');
        $suggestion = $this->inboundTasks->suggest($actor, $warehouseId, $ruleVersionId);
        $candidates = [];

        foreach ($suggestion['proposed_tasks'] as $task) {
            $groupHash = substr(hash('sha256', $warehouseId.'|'.$task['group_key']), 0, 16);
            $grouping = [];

            foreach ($task['grouping'] as $key => $value) {
                if (is_scalar($value) || $value === null) {
                    $grouping[$key] = $value;
                }
            }

            $candidates[] = [
                'candidate_key' => 'group:'.$groupHash,
                'planned_quantity' => (string) $task['planned_quantity'],
                'source_count' => count($task['sources']),
                'grouping' => $grouping,
                'warehouse_id' => $warehouseId,
            ];
        }

        $recommendations = array_map(static fn (array $candidate): array => [
            'candidate_key' => $candidate['candidate_key'],
            'reason' => '按当前入库聚合规则与自定义策略生成分组，计划数量 '
                .$candidate['planned_quantity'].'，来源 '.$candidate['source_count'].' 条',
            'quantity' => $candidate['planned_quantity'],
        ], $candidates);
        $rule = $suggestion['rule_version'];
        $dataLimits = [
            '仅基于当前已审核入库单、活动任务占用与入库聚合规则/策略。',
            '仅生成建议，不创建入库任务或变更任务状态。',
        ];

        if ($suggestion['strategy_fallback_reason'] !== null) {
            $dataLimits[] = '声明式策略执行异常，已回退安全默认：'.$suggestion['strategy_fallback_reason'];
        }

        return [
            'parameters' => ['rule_version_id' => $ruleVersionId] + $parameters,
            'candidates' => $candidates,
            'baseline' => [
                'summary' => '按当前入库聚合规则生成 '.count($recommendations).' 个任务分组建议。',
                'recommendations' => $recommendations,
                'data_limits' => $dataLimits,
            ],
            'strategy_version_id' => $suggestion['strategy_version_id'],
            'legacy_version' => [
                'rule_version_id' => $rule->getKey(),
                'rule_version' => $rule->version,
                'strategy' => $rule->strategy,
            ],
            'data_sources' => ['inbound_documents', 'inbound_tasks', 'inbound_task_rule_versions', 'custom_strategy_versions'],
            'policy_fallback_reason' => $suggestion['strategy_fallback_reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function waveContext(User $actor, int $warehouseId, array $parameters): array
    {
        $this->assertScenarioPermission($actor, StrategyType::OutboundWave, null);
        $ruleVersionId = $this->optionalIntParameter($parameters, 'rule_version_id', '波次规则版本无效');
        $preview = $this->waves->preview($actor, $warehouseId, $ruleVersionId);
        $candidates = [];

        foreach ($preview['selected'] as $task) {
            $ageHours = $task->created_at === null
                ? 0.0
                : round($task->created_at->diffInMinutes(now()) / 60, 3);
            $candidates[] = [
                'candidate_key' => 'task:'.$task->id,
                'task_id' => (int) $task->id,
                'task_no' => $task->task_no,
                'priority' => (int) $task->priority,
                'planned_quantity' => (string) $task->planned_quantity,
                'item_id' => (int) $task->item_id,
                'lot_id' => (int) $task->lot_id,
                'location_id' => (int) $task->location_id,
                'document_id' => (int) $task->document_id,
                'biz_type' => $task->document?->biz_type?->value,
                'partner_id' => $task->document?->partner_id === null ? null : (int) $task->document->partner_id,
                'age_hours' => $ageHours,
                'current_wave_id' => $task->current_wave_id === null ? null : (int) $task->current_wave_id,
                'warehouse_id' => $warehouseId,
            ];
        }

        $recommendations = array_map(static fn (array $candidate): array => [
            'candidate_key' => $candidate['candidate_key'],
            'reason' => '任务 '.$candidate['task_no'].' 优先级 '.$candidate['priority']
                .'，计划数量 '.$candidate['planned_quantity'].'，按当前波次规则与策略入选',
            'quantity' => $candidate['planned_quantity'],
        ], $candidates);
        $rule = $preview['rule_version'];
        $excludedCount = count($preview['excluded']);
        $dataLimits = [
            '仅基于当前待执行出库任务、有效预占与出库波次规则/策略。',
            '仅生成波次/拣货任务选择建议，不创建波次、不释放波次、不预占库存。',
        ];

        if ($preview['strategy_fallback_reason'] !== null) {
            $dataLimits[] = '声明式策略执行异常，已回退安全默认：'.$preview['strategy_fallback_reason'];
        }

        return [
            'parameters' => ['rule_version_id' => $ruleVersionId] + $parameters,
            'candidates' => $candidates,
            'baseline' => [
                'summary' => '按当前波次规则生成 '.count($recommendations).' 个任务建议，'
                    .$excludedCount.' 个候选已被规则排除。',
                'recommendations' => $recommendations,
                'data_limits' => $dataLimits,
            ],
            'strategy_version_id' => $preview['strategy_version_id'],
            'legacy_version' => [
                'rule_version_id' => $rule->getKey(),
                'rule_version' => $rule->version,
                'strategy' => $rule->strategy,
            ],
            'data_sources' => ['outbound_tasks', 'stock_reservations', 'outbound_wave_rule_versions', 'custom_strategy_versions'],
            'policy_fallback_reason' => $preview['strategy_fallback_reason'],
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function transferContext(User $actor, int $warehouseId, array $parameters): array
    {
        $this->assertScenarioPermission($actor, StrategyType::CrossWarehousePlanning, null);
        $rawDemands = $parameters['demands'] ?? null;

        if (! is_array($rawDemands) || $rawDemands === []) {
            throw new BusinessRuleException('跨仓调度建议至少需要一条需求');
        }

        $policyVersionId = $this->optionalIntParameter($parameters, 'policy_version_id', '跨仓策略版本无效');
        $preview = $this->transfers->preview($actor, [
            'demands' => $rawDemands,
            'policy_version_id' => $policyVersionId,
        ]);
        $result = $preview['result'];
        $candidates = [];

        foreach ($result['demands'] as $demand) {
            $targetId = (int) $demand['target_warehouse_id'];
            $itemId = (int) $demand['item_id'];

            foreach ($demand['candidate_sources'] as $source) {
                if (! $source['eligible']) {
                    continue;
                }

                $sourceId = (int) $source['source_warehouse_id'];
                $candidates[] = [
                    'candidate_key' => 'source:'.$sourceId.':target:'.$targetId.':item:'.$itemId,
                    'source_warehouse_id' => $sourceId,
                    'target_warehouse_id' => $targetId,
                    'item_id' => $itemId,
                    'requested_quantity' => (string) $demand['requested_quantity'],
                    'to_location_id' => $demand['to_location_id'] === null ? null : (int) $demand['to_location_id'],
                    'on_hand_quantity' => $source['on_hand_quantity'],
                    'active_reserved_quantity' => $source['active_reserved_quantity'],
                    'in_transit_outbound_quantity' => $source['in_transit_outbound_quantity'],
                    'safety_stock_quantity' => $source['safety_stock_quantity'],
                    'available_quantity' => $source['available_quantity'],
                    'distance_km' => $source['distance_km'],
                    'cost_per_unit' => $source['cost_per_unit'],
                    'score' => $source['score'],
                    'eligible' => true,
                ];
            }
        }

        $keyByDemandAndSource = [];

        foreach ($candidates as $candidate) {
            $keyByDemandAndSource[$candidate['target_warehouse_id'].'|'.$candidate['item_id'].'|'.$candidate['source_warehouse_id']] = $candidate['candidate_key'];
        }

        $recommendations = [];
        $shortageNotes = [];

        foreach ($result['demands'] as $demand) {
            $targetId = (int) $demand['target_warehouse_id'];
            $itemId = (int) $demand['item_id'];

            foreach ($demand['allocations'] as $allocation) {
                $sourceId = (int) $allocation['source_warehouse_id'];
                $key = $keyByDemandAndSource[$targetId.'|'.$itemId.'|'.$sourceId] ?? null;

                if ($key === null) {
                    continue;
                }

                $recommendations[] = [
                    'candidate_key' => $key,
                    'source_warehouse_id' => $sourceId,
                    'target_warehouse_id' => $targetId,
                    'item_id' => $itemId,
                    'quantity' => (string) $allocation['quantity'],
                    'reason' => '来源仓 '.$sourceId.' 可调拨 '.$allocation['quantity']
                        .' 至目标仓 '.$targetId.'，满足安全库存与路线约束',
                ];
            }

            if (Quantity::isPositive((string) $demand['shortage_quantity'])) {
                $shortageNotes[] = '目标仓 '.$targetId.' 商品 '.$itemId.' 预计缺口 '.$demand['shortage_quantity'];
            }
        }

        $policyVersion = $preview['policy_version'];
        $dataLimits = [
            '可调拨量=账面库存-有效预占-安全库存；在途调拨出库已从来源仓账面扣减，不重复扣减。',
            '仅生成调度建议，不创建调拨单、不改库存；执行仍需确认计划并走单据审核。',
        ];

        if ($result['strategy_fallback_reasons'] ?? []) {
            $dataLimits[] = '声明式策略执行异常，已回退安全默认：'.implode('；', $result['strategy_fallback_reasons']);
        }

        return [
            'parameters' => [
                'demands' => array_map(static fn (array $demand): array => [
                    'target_warehouse_id' => (int) $demand['target_warehouse_id'],
                    'item_id' => (int) $demand['item_id'],
                    'quantity' => (string) $demand['requested_quantity'],
                    'to_location_id' => $demand['to_location_id'] === null ? null : (int) $demand['to_location_id'],
                ], $result['demands']),
                'policy_version_id' => $policyVersionId,
            ],
            'candidates' => $candidates,
            'baseline' => [
                'summary' => '按当前跨仓规划策略生成 '.count($recommendations).' 条来源调拨建议'
                    .($shortageNotes === [] ? '。' : '，存在缺口：'.implode('；', $shortageNotes).'。'),
                'recommendations' => $recommendations,
                'data_limits' => $dataLimits,
            ],
            'strategy_version_id' => $result['strategy_version_id'],
            'legacy_version' => [
                'policy_version_id' => $policyVersion->getKey(),
                'policy_version' => $policyVersion->version,
            ],
            'data_sources' => ['stock_balances', 'stock_reservations', 'in_transit_transfers', 'safety_stocks', 'transfer_routes', 'transfer_plan_policy_versions', 'custom_strategy_versions'],
            'policy_fallback_reason' => ($result['strategy_fallback_reasons'] ?? []) === []
                ? null
                : implode('；', $result['strategy_fallback_reasons']),
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function optionalIntParameter(array $parameters, string $key, string $message): ?int
    {
        if (! array_key_exists($key, $parameters) || $parameters[$key] === null || $parameters[$key] === '') {
            return null;
        }

        $raw = $parameters[$key];
        $valid = is_int($raw) || (is_string($raw) && ctype_digit($raw));

        if (! $valid || (int) $raw < 1) {
            throw new BusinessRuleException($message);
        }

        return (int) $raw;
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, mixed>  $decision
     * @return list<array<string, mixed>>
     */
    private function selectedCandidates(array $candidates, array $decision): array
    {
        $selected = [];

        foreach ($decision['selected'] as $item) {
            $selected[] = $candidates[$item['index']];
        }

        return $selected;
    }

    private function assertScenarioPermission(User $actor, StrategyType $scenario, ?string $recommendationMode): void
    {
        $permission = match ($scenario) {
            StrategyType::Recommendation => $recommendationMode === 'outbound_suggestion'
                ? 'outbound.order.view'
                : 'basic.location.view',
            StrategyType::InboundAggregation => 'inbound.task.view',
            StrategyType::OutboundWave => 'outbound.wave.view',
            StrategyType::CrossWarehousePlanning => 'stock.transfer.plan.view',
        };

        if (! $actor->hasPermission($permission)) {
            throw new AuthorizationException('没有权限读取该场景的 Agent 建议上下文');
        }
    }
}
