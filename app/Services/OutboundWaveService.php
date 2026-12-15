<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\OutboundTaskStatus;
use App\Enums\OutboundWaveStatus;
use App\Enums\PickingStrategy;
use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\OutboundWave;
use App\Models\OutboundWaveRuleVersion;
use App\Models\OutboundWaveTask;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\AgentExecutionGrant;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 同仓出库波次的创建、释放与取消。
 */
class OutboundWaveService
{
    public function __construct(
        private readonly OutboundWaveRuleService $rules,
        private readonly OutboundNumberService $numbers,
        private readonly OutboundPickingService $picking,
        private readonly CustomStrategyService $strategies,
    ) {}

    /**
     * 只读预览：返回符合规则的任务和未入选原因。
     *
     * @return array{rule_version: OutboundWaveRuleVersion, selected: Collection<int, OutboundTask>, excluded: list<array{task: OutboundTask, reason: string}>, strategy_version_id: int|null, strategy_used_default: bool, strategy_fallback_reason: string|null}
     */
    public function preview(
        User $actor,
        int $warehouseId,
        ?int $ruleVersionId = null,
        ?AgentExecutionGrant $grant = null,
    ): array {
        $this->assertPermission($actor, 'outbound.wave.view', $grant);
        WarehouseAccess::assert($actor, $warehouseId);
        $rule = $this->rules->resolve($ruleVersionId);
        $evaluated = $this->evaluateCandidates($rule, $warehouseId, false);

        return [
            'rule_version' => $rule,
            'selected' => $evaluated['selected'],
            'excluded' => $evaluated['excluded'],
            'strategy_version_id' => $evaluated['strategy_version_id'] ?? null,
            'strategy_used_default' => $evaluated['strategy_used_default'],
            'strategy_fallback_reason' => $evaluated['strategy_fallback_reason'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $actor, array $data, ?AgentExecutionGrant $grant = null): OutboundWave
    {
        $this->assertPermission($actor, 'outbound.wave.create', $grant);
        $warehouseId = (int) ($data['warehouse_id'] ?? 0);

        if ($warehouseId === 0) {
            throw new BusinessRuleException('必须指定仓库');
        }

        WarehouseAccess::assert($actor, $warehouseId);
        $ruleVersionId = isset($data['rule_version_id']) ? (int) $data['rule_version_id'] : null;
        $rule = $this->rules->resolve($ruleVersionId);
        $requestedStrategy = isset($data['picking_strategy']) && is_string($data['picking_strategy'])
            ? $data['picking_strategy']
            : null;
        $rawStrategy = $requestedStrategy ?? ($rule->rules['default_strategy'] ?? null);
        $strategy = is_string($rawStrategy) ? PickingStrategy::tryFrom($rawStrategy) : null;

        if (! $strategy instanceof PickingStrategy) {
            throw new BusinessRuleException('必须选择有效的拣货策略');
        }

        $allowed = $rule->rules['allowed_strategies'] ?? [];
        $allowedValues = is_array($allowed)
            ? array_values(array_map(static fn (mixed $value): string => (string) $value, $allowed))
            : [];

        if (! in_array($strategy->value, $allowedValues, true)) {
            throw new BusinessRuleException('拣货策略不在当前波次规则允许范围内');
        }

        $key = trim((string) ($data['idempotency_key'] ?? ''));

        if ($key === '') {
            throw new BusinessRuleException('创建波次必须提供幂等键');
        }

        $remark = isset($data['remark']) ? trim((string) $data['remark']) : null;
        $remark = $remark === '' ? null : $remark;
        $requestHash = $this->requestHash($warehouseId, $ruleVersionId, $requestedStrategy, $remark);

        try {
            return DB::transaction(function () use (
                $actor,
                $warehouseId,
                $ruleVersionId,
                $rule,
                $strategy,
                $key,
                $remark,
                $requestHash,
            ): OutboundWave {
                $existing = OutboundWave::query()
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->assertSameCreateRequest($existing, $actor, $requestHash);

                    return $existing;
                }

                $evaluated = $this->evaluateCandidates($rule, $warehouseId, true);
                $selected = $evaluated['selected'];

                if ($selected->isEmpty()) {
                    $errors = [];

                    foreach ($evaluated['excluded'] as $excluded) {
                        $errors[] = [
                            'task_id' => $excluded['task']->getKey(),
                            'task_no' => $excluded['task']->task_no,
                            'reason' => $excluded['reason'],
                        ];
                    }

                    throw new BusinessRuleException(
                        '没有符合条件的待执行出库任务',
                        $errors === [] ? [] : ['candidates' => $errors],
                    );
                }

                $total = '0.000';

                foreach ($selected as $task) {
                    $total = Quantity::add($total, (string) $task->planned_quantity);
                }

                $wave = OutboundWave::query()->create([
                    'wave_no' => $this->numbers->nextWave(),
                    'warehouse_id' => $warehouseId,
                    'status' => OutboundWaveStatus::Planned,
                    'rule_version_id' => $rule->getKey(),
                    'strategy_version_id' => $evaluated['strategy_version_id'] ?? null,
                    'requested_rule_version_id' => $ruleVersionId,
                    'picking_strategy' => $strategy,
                    'request_hash' => $requestHash,
                    'idempotency_key' => $key,
                    'task_count' => $selected->count(),
                    'planned_quantity' => $total,
                    'remark' => $remark,
                    'created_by' => $actor->getKey(),
                ]);

                foreach ($selected as $task) {
                    $statusBefore = $task->status;
                    $task->update([
                        'status' => OutboundTaskStatus::Waved,
                        'current_wave_id' => $wave->getKey(),
                    ]);
                    OutboundTaskEvent::query()->create([
                        'outbound_task_id' => $task->getKey(),
                        'event_type' => 'waved',
                        'quantity' => null,
                        'actor_id' => $actor->getKey(),
                        'actor_type' => 'user',
                        'idempotency_key' => null,
                        'payload' => [
                            'wave_id' => $wave->getKey(),
                            'wave_no' => $wave->wave_no,
                            'status_before' => $statusBefore->value,
                            'status_after' => OutboundTaskStatus::Waved->value,
                        ],
                        'created_at' => now(),
                    ]);
                    OutboundWaveTask::query()->create([
                        'outbound_wave_id' => $wave->getKey(),
                        'outbound_task_id' => $task->getKey(),
                        'planned_quantity' => $task->planned_quantity,
                        'priority' => $task->priority,
                    ]);
                }

                return $wave;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = OutboundWave::query()->where('idempotency_key', $key)->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertSameCreateRequest($existing, $actor, $requestHash);

            return $existing;
        } catch (BusinessRuleException $exception) {
            if ($key !== null) {
                $existing = OutboundWave::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    $this->assertSameCreateRequest($existing, $actor, $requestHash);

                    return $existing;
                }
            }

            throw $exception;
        }
    }

    public function release(User $actor, OutboundWave $wave, ?AgentExecutionGrant $grant = null): OutboundWave
    {
        $this->assertPermission($actor, 'outbound.wave.release', $grant);
        WarehouseAccess::assert($actor, $wave->warehouse_id);

        return DB::transaction(function () use ($actor, $wave): OutboundWave {
            $locked = OutboundWave::query()->whereKey($wave->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === OutboundWaveStatus::Released) {
                return $locked;
            }

            if ($locked->status === OutboundWaveStatus::Cancelled) {
                throw new BusinessRuleException('已取消的波次不能释放');
            }

            $links = OutboundWaveTask::query()
                ->where('outbound_wave_id', $locked->getKey())
                ->orderBy('id')
                ->get();

            if ($links->isEmpty()) {
                throw new BusinessRuleException('波次没有任务，不能释放');
            }

            $taskIds = array_values($links
                ->pluck('outbound_task_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all());
            $documentIds = array_values(OutboundTask::query()
                ->whereIn('id', $taskIds)
                ->pluck('document_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all());
            /** @var Collection<int, Document> $documents */
            $documents = Document::query()
                ->whereIn('id', $documentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            /** @var Collection<int, OutboundTask> $tasks */
            $tasks = OutboundTask::query()
                ->whereIn('id', $taskIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $dimensions = [];

            foreach ($tasks as $task) {
                $dimensions[] = [
                    $task->warehouse_id,
                    $task->location_id,
                    $task->item_id,
                    $task->lot_id,
                ];
            }

            $dimensions = array_values(array_unique($dimensions, SORT_REGULAR));
            usort($dimensions, static fn (array $left, array $right): int => $left <=> $right);
            $onHandByDimension = [];

            foreach ($dimensions as $dimension) {
                [$warehouseId, $locationId, $itemId, $lotId] = $dimension;
                $balance = StockBalance::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('location_id', $locationId)
                    ->where('item_id', $itemId)
                    ->where('lot_id', $lotId)
                    ->lockForUpdate()
                    ->first();
                $onHandByDimension[implode('|', $dimension)] = $balance === null
                    ? '0.000'
                    : Quantity::normalize((string) $balance->quantity);
            }

            $reservationIds = [];

            foreach ($tasks as $task) {
                if ($task->stock_reservation_id !== null) {
                    $reservationIds[] = (int) $task->stock_reservation_id;
                }
            }

            $reservationIds = array_values(array_unique($reservationIds));
            sort($reservationIds);
            /** @var Collection<int, StockReservation> $reservations */
            $reservations = StockReservation::query()
                ->whereIn('id', $reservationIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $reservationUsage = [];

            foreach ($links as $link) {
                $task = $tasks->get($link->outbound_task_id);

                if (! $task instanceof OutboundTask) {
                    throw new BusinessRuleException('波次任务不存在，不能释放波次');
                }

                if ($task->status !== OutboundTaskStatus::Waved
                    || $task->current_wave_id !== $locked->getKey()
                    || $task->warehouse_id !== $locked->warehouse_id) {
                    throw new BusinessRuleException('任务 '.$task->task_no.' 状态已变化，不能释放波次');
                }

                $document = $documents->get($task->document_id);

                if (! $document instanceof Document
                    || $document->doc_type !== DocumentType::Outbound
                    || $document->status !== DocumentStatus::Draft
                    || $document->warehouse_id !== $locked->warehouse_id) {
                    throw new BusinessRuleException('来源出库单状态不可释放，任务 '.$task->task_no);
                }

                $reservation = $task->stock_reservation_id === null
                    ? null
                    : $reservations->get($task->stock_reservation_id);

                if (! $reservation instanceof StockReservation
                    || $reservation->status !== 'active'
                    || $reservation->expires_at->lte(now())
                    || $reservation->warehouse_id !== $locked->warehouse_id
                    || $reservation->document_id !== $task->document_id
                    || $reservation->document_line_id !== $task->document_line_id
                    || $reservation->location_id !== $task->location_id
                    || $reservation->item_id !== $task->item_id
                    || $reservation->lot_id !== $task->lot_id
                    || Quantity::compare((string) $reservation->quantity, (string) $task->planned_quantity) < 0) {
                    throw new BusinessRuleException('任务 '.$task->task_no.' 的有效预占已失效，不能释放波次');
                }

                $reservationUsage[$reservation->getKey()] = Quantity::add(
                    $reservationUsage[$reservation->getKey()] ?? '0.000',
                    (string) $task->planned_quantity,
                );
            }

            foreach ($reservationUsage as $reservationId => $usedQuantity) {
                $reservation = $reservations->get($reservationId);

                if (! $reservation instanceof StockReservation
                    || Quantity::compare((string) $reservation->quantity, $usedQuantity) < 0) {
                    throw new BusinessRuleException('任务预占数量不足以覆盖波次任务，不能释放波次');
                }
            }

            foreach ($dimensions as $dimension) {
                [$warehouseId, $locationId, $itemId, $lotId] = $dimension;
                $onHand = $onHandByDimension[implode('|', $dimension)] ?? '0.000';
                $activeReservations = StockReservation::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('location_id', $locationId)
                    ->where('item_id', $itemId)
                    ->where('lot_id', $lotId)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->get(['quantity']);
                $activeTotal = '0.000';

                foreach ($activeReservations as $reservation) {
                    $activeTotal = Quantity::add($activeTotal, (string) $reservation->quantity);
                }

                if (Quantity::isNegative(Quantity::sub($onHand, $activeTotal))) {
                    throw new BusinessRuleException('当前可分配量不足，波次任务预占已失效');
                }
            }

            $snapshot = $this->picking->plan($locked, $locked->picking_strategy->value);
            $locked->update([
                'status' => OutboundWaveStatus::Released,
                'released_by' => $actor->getKey(),
                'released_at' => now(),
                'release_snapshot' => $snapshot,
            ]);

            foreach ($tasks as $task) {
                $statusBefore = $task->status;
                $task->update(['status' => OutboundTaskStatus::Released]);
                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $task->getKey(),
                    'event_type' => 'released',
                    'quantity' => null,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => null,
                    'payload' => [
                        'wave_id' => $locked->getKey(),
                        'wave_no' => $locked->wave_no,
                        'status_before' => $statusBefore->value,
                        'status_after' => OutboundTaskStatus::Released->value,
                    ],
                    'created_at' => now(),
                ]);
            }

            return $locked->refresh();
        }, attempts: 3);
    }

    public function cancel(User $actor, OutboundWave $wave, ?string $reason = null): OutboundWave
    {
        $this->assertPermission($actor, 'outbound.wave.cancel');
        WarehouseAccess::assert($actor, $wave->warehouse_id);

        return DB::transaction(function () use ($actor, $wave, $reason): OutboundWave {
            $locked = OutboundWave::query()->whereKey($wave->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === OutboundWaveStatus::Cancelled) {
                return $locked;
            }

            $taskIds = array_values(OutboundWaveTask::query()
                ->where('outbound_wave_id', $locked->getKey())
                ->orderBy('outbound_task_id')
                ->pluck('outbound_task_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all());
            $tasks = OutboundTask::query()
                ->with(['document', 'reservation'])
                ->whereIn('id', $taskIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $hasStartedPicking = $tasks->contains(static fn (OutboundTask $task): bool => in_array(
                $task->status,
                [
                    OutboundTaskStatus::InProgress,
                    OutboundTaskStatus::PartiallyPicked,
                    OutboundTaskStatus::PendingReview,
                    OutboundTaskStatus::Reviewed,
                    OutboundTaskStatus::Exception,
                ],
                true,
            ));

            if ($hasStartedPicking) {
                throw new BusinessRuleException('波次存在已开始执行的任务，不能取消波次');
            }

            foreach ($tasks as $task) {
                if ($task->current_wave_id === $locked->getKey()
                    && in_array($task->status, [OutboundTaskStatus::Waved, OutboundTaskStatus::Released], true)) {
                    $statusBefore = $task->status;
                    $statusAfter = $this->sourceInvalidReason($task) === null
                        ? OutboundTaskStatus::Pending
                        : OutboundTaskStatus::Cancelled;
                    $remainingBefore = (string) $task->remaining_quantity;
                    $cancelledAfter = Quantity::add((string) $task->cancelled_quantity, $remainingBefore);

                    if ($statusAfter === OutboundTaskStatus::Cancelled) {
                        if ($task->stock_reservation_id !== null) {
                            $reservation = StockReservation::query()
                                ->whereKey($task->stock_reservation_id)
                                ->lockForUpdate()
                                ->first();

                            if ($reservation instanceof StockReservation && $reservation->status === 'active') {
                                $reservation->update([
                                    'status' => 'released',
                                    'resolved_at' => now(),
                                ]);
                            }
                        }

                        $task->update([
                            'status' => $statusAfter,
                            'current_wave_id' => null,
                            'cancelled_quantity' => $cancelledAfter,
                            'remaining_quantity' => '0.000',
                            'cancelled_by' => $actor->getKey(),
                            'cancelled_at' => now(),
                            'cancel_reason' => $reason,
                        ]);
                    } else {
                        $task->update([
                            'status' => $statusAfter,
                            'current_wave_id' => null,
                        ]);
                    }
                    OutboundTaskEvent::query()->create([
                        'outbound_task_id' => $task->getKey(),
                        'event_type' => $statusAfter === OutboundTaskStatus::Cancelled
                            ? 'cancelled'
                            : 'returned_to_pending',
                        'quantity' => $remainingBefore,
                        'actor_id' => $actor->getKey(),
                        'actor_type' => 'user',
                        'idempotency_key' => null,
                        'payload' => [
                            'scope' => 'wave_cancel',
                            'wave_id' => $locked->getKey(),
                            'wave_no' => $locked->wave_no,
                            'reason' => $reason,
                            'status_before' => $statusBefore->value,
                            'status_after' => $statusAfter->value,
                            'cancelled_quantity_after' => $statusAfter === OutboundTaskStatus::Cancelled
                                ? $cancelledAfter
                                : null,
                        ],
                        'created_at' => now(),
                    ]);
                }
            }

            $locked->update([
                'status' => OutboundWaveStatus::Cancelled,
                'cancelled_by' => $actor->getKey(),
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * @return array{selected: Collection<int, OutboundTask>, excluded: list<array{task: OutboundTask, reason: string}>, strategy_version_id: int|null, strategy_used_default: bool, strategy_fallback_reason: string|null}
     */
    private function evaluateCandidates(OutboundWaveRuleVersion $rule, int $warehouseId, bool $lock): array
    {
        $ruleData = $rule->rules;
        $filters = is_array($ruleData['filters'] ?? null) ? $ruleData['filters'] : [];
        $warehouseIds = is_array($filters['warehouse_ids'] ?? null)
            ? array_values(array_map(static fn (mixed $value): int => (int) $value, $filters['warehouse_ids']))
            : [];
        $bizTypes = is_array($filters['biz_types'] ?? null)
            ? array_values(array_map(static fn (mixed $value): string => (string) $value, $filters['biz_types']))
            : [];
        $partnerIds = is_array($filters['partner_ids'] ?? null)
            ? array_values(array_map(static fn (mixed $value): int => (int) $value, $filters['partner_ids']))
            : [];
        $priorityMin = is_int($filters['priority_min'] ?? null) ? $filters['priority_min'] : null;
        $windowHours = is_int($ruleData['window_hours'] ?? null) ? $ruleData['window_hours'] : null;
        $maxTasks = is_int($ruleData['max_tasks'] ?? null) ? $ruleData['max_tasks'] : null;
        $maxTotal = is_string($ruleData['max_total_quantity'] ?? null)
            ? $ruleData['max_total_quantity']
            : null;
        $query = OutboundTask::query()
            ->with(['document', 'reservation'])
            ->where('warehouse_id', $warehouseId)
            ->orderByDesc('priority')
            ->orderBy('created_at')
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $tasks = $query->get();
        /** @var Collection<int, OutboundTask> $selected */
        $selected = new Collection;
        $excluded = [];
        $total = '0.000';

        foreach ($tasks as $task) {
            $document = $task->document;
            $reason = $this->taskPlanningReason($task);

            if ($reason === null && $warehouseIds !== [] && ! in_array($task->warehouse_id, $warehouseIds, true)) {
                $reason = '仓库不在规则范围内';
            } elseif ($reason === null && $bizTypes !== [] && ! in_array($document?->biz_type?->value, $bizTypes, true)) {
                $reason = '业务类型不在规则范围内';
            } elseif ($reason === null && $partnerIds !== [] && ! in_array($document?->partner_id, $partnerIds, true)) {
                $reason = '往来单位不在规则范围内';
            } elseif ($reason === null && $priorityMin !== null && $task->priority < $priorityMin) {
                $reason = '优先级低于规则要求';
            } elseif ($reason === null
                && $windowHours !== null
                && $task->created_at !== null
                && $task->created_at->lt(now()->subHours($windowHours))) {
                $reason = '超出规则时间窗口';
            } elseif ($reason === null && $maxTasks !== null && $selected->count() >= $maxTasks) {
                $reason = '超出波次任务数量上限';
            } elseif ($reason === null
                && $maxTotal !== null
                && Quantity::compare(Quantity::add($total, (string) $task->planned_quantity), $maxTotal) > 0) {
                $reason = '超出波次总数量上限';
            }

            if ($reason !== null) {
                $excluded[] = ['task' => $task, 'reason' => $reason];

                continue;
            }

            $selected->push($task);
            $total = Quantity::add($total, (string) $task->planned_quantity);
        }

        $candidates = [];

        foreach ($selected as $index => $task) {
            $document = $task->document;
            $ageHours = $task->created_at === null
                ? null
                : round($task->created_at->diffInMinutes(now()) / 60, 3);
            $candidates[] = [
                'task_id' => (int) $task->getKey(),
                'warehouse_id' => (int) $task->warehouse_id,
                'priority' => (int) $task->priority,
                'planned_quantity' => (string) $task->planned_quantity,
                'item_id' => (int) $task->item_id,
                'lot_id' => (int) $task->lot_id,
                'location_id' => (int) $task->location_id,
                'document_id' => (int) $task->document_id,
                'biz_type' => $document->biz_type->value,
                'partner_id' => $document->partner_id === null ? null : (int) $document->partner_id,
                'age_hours' => $ageHours,
                'current_wave_id' => $task->current_wave_id === null ? null : (int) $task->current_wave_id,
            ];
        }

        $decision = $this->strategies->runtimeDecision(StrategyType::OutboundWave, [
            'warehouse_id' => $warehouseId,
            'rule_version_id' => $rule->getKey(),
            'picking_strategy' => is_string($rule->rules['default_strategy'] ?? null)
                ? $rule->rules['default_strategy']
                : null,
        ], $candidates);
        $customSelected = new Collection;

        foreach ($decision['selected'] as $item) {
            $task = $selected->get($item['index']);

            if ($task instanceof OutboundTask) {
                $customSelected->push($task);
            }
        }

        foreach ($decision['excluded'] as $item) {
            $task = $selected->get($item['index']);

            if ($task instanceof OutboundTask) {
                $excluded[] = ['task' => $task, 'reason' => '自定义策略：'.$item['reason']];
            }
        }

        return [
            'selected' => $customSelected,
            'excluded' => $excluded,
            'strategy_version_id' => $decision['strategy_version_id'],
            'strategy_used_default' => $decision['used_default'],
            'strategy_fallback_reason' => $decision['fallback_reason'],
        ];
    }

    private function requestHash(
        int $warehouseId,
        ?int $ruleVersionId,
        ?string $requestedStrategy,
        ?string $remark,
    ): string {
        return hash('sha256', json_encode([
            'warehouse_id' => $warehouseId,
            'rule_version_id' => $ruleVersionId,
            'picking_strategy' => $requestedStrategy,
            'remark' => $remark,
        ], JSON_THROW_ON_ERROR));
    }

    private function taskPlanningReason(OutboundTask $task): ?string
    {
        if ($task->status !== OutboundTaskStatus::Pending || $task->current_wave_id !== null) {
            return in_array($task->status, [OutboundTaskStatus::Waved, OutboundTaskStatus::Released], true)
                || $task->current_wave_id !== null
                ? '已属于其他活动波次'
                : '任务状态不可规划';
        }

        return $this->sourceInvalidReason($task);
    }

    private function sourceInvalidReason(OutboundTask $task): ?string
    {
        $document = $task->document;

        if (! $document instanceof Document
            || $document->doc_type !== DocumentType::Outbound
            || $document->status !== DocumentStatus::Draft
            || $document->warehouse_id !== $task->warehouse_id) {
            return '来源单据非草稿出库单';
        }

        $reservation = $task->reservation;

        if (! $reservation instanceof StockReservation
            || $reservation->status !== 'active'
            || $reservation->expires_at->lte(now())
            || $reservation->warehouse_id !== $task->warehouse_id
            || $reservation->document_id !== $task->document_id
            || $reservation->document_line_id !== $task->document_line_id
            || $reservation->location_id !== $task->location_id
            || $reservation->item_id !== $task->item_id
            || $reservation->lot_id !== $task->lot_id
            || Quantity::compare((string) $reservation->quantity, (string) $task->planned_quantity) < 0) {
            return '有效预占已失效';
        }

        return null;
    }

    private function assertSameCreateRequest(OutboundWave $existing, User $actor, string $requestHash): void
    {
        if ($existing->created_by !== $actor->getKey() || $existing->request_hash !== $requestHash) {
            throw new BusinessRuleException('幂等键已用于不同的波次创建请求');
        }
    }

    private function assertPermission(User $actor, string $permission, ?AgentExecutionGrant $grant = null): void
    {
        if (! $actor->hasPermission($permission) && ! ($grant !== null && $grant->permits($actor, $permission))) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }
}
