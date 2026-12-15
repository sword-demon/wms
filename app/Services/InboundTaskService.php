<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\InboundTaskOrigin;
use App\Enums\InboundTaskStatus;
use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\InboundTask;
use App\Models\InboundTaskCommand;
use App\Models\InboundTaskEvent;
use App\Models\InboundTaskRuleVersion;
use App\Models\InboundTaskSource;
use App\Models\User;
use App\Support\AgentExecutionGrant;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 入库任务规划与执行闭环：规则聚合、显式拆分、分配、进度、取消与来源作废联动。
 *
 * 任务只记录作业事实，不直接改库存余额；库存变化仍由入库单审核/作废与 StockService 完成。
 */
class InboundTaskService
{
    public function __construct(
        private readonly InboundTaskRuleService $rules,
        private readonly InboundTaskNumberService $numbers,
        private readonly AuditLogger $audit,
        private readonly CustomStrategyService $strategies,
    ) {}

    /**
     * 按已发布规则聚合符合条件的入库单明细，重复触发只处理尚未被活动任务占用的来源。
     *
     * @return array{tasks: Collection<int, InboundTask>, rule_version: InboundTaskRuleVersion, eligible_lines: int, skipped_lines: int, replayed: bool, strategy_version_id: int|null, strategy_used_default: bool, strategy_fallback_reason: string|null}
     */
    public function aggregate(
        User $actor,
        ?int $warehouseId = null,
        ?int $ruleVersionId = null,
        ?string $idempotencyKey = null,
        ?AgentExecutionGrant $grant = null,
    ): array {
        $this->assertPermission($actor, 'inbound.task.create', $grant);
        $warehouseIds = $this->scopeWarehouseIds($actor, $warehouseId);
        $key = $idempotencyKey === null ? null : trim($idempotencyKey);
        $key = $key === '' ? null : $key;

        if ($key !== null) {
            $existing = InboundTaskCommand::query()->where('idempotency_key', $key)->first();

            if ($existing !== null) {
                return $this->replayAggregateCommand($existing, $actor, $warehouseId, $ruleVersionId);
            }
        }

        $rule = $this->rules->resolve($ruleVersionId);

        try {
            return DB::transaction(function () use (
                $actor,
                $rule,
                $warehouseIds,
                $key,
                $warehouseId,
                $ruleVersionId,
            ): array {
                if ($key !== null) {
                    $existing = InboundTaskCommand::query()
                        ->where('idempotency_key', $key)
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        return $this->replayAggregateCommand($existing, $actor, $warehouseId, $ruleVersionId);
                    }
                }

                $plan = $this->plan($rule, $warehouseIds, true);
                $strategyVersionId = isset($plan['strategy_version_id'])
                    ? (int) $plan['strategy_version_id']
                    : null;
                /** @var Collection<int, InboundTask> $tasks */
                $tasks = new Collection;

                foreach ($plan['chunks'] as $chunk) {
                    $tasks->push($this->persistTask(
                        $actor,
                        $rule,
                        InboundTaskOrigin::Aggregation,
                        null,
                        null,
                        $chunk,
                        $strategyVersionId,
                    ));
                }

                if ($key !== null) {
                    InboundTaskCommand::query()->create([
                        'idempotency_key' => $key,
                        'command' => 'aggregate',
                        'actor_id' => $actor->getKey(),
                        'warehouse_id' => $warehouseId,
                        'requested_rule_version_id' => $ruleVersionId,
                        'resolved_rule_version_id' => $rule->getKey(),
                        'result' => [
                            'task_ids' => $tasks->map(static fn (InboundTask $task): int => (int) $task->getKey())->all(),
                            'eligible_lines' => $plan['eligible_lines'],
                            'skipped_lines' => $plan['skipped_lines'],
                            'strategy_version_id' => $strategyVersionId,
                        ],
                    ]);
                }

                return [
                    'tasks' => $tasks,
                    'rule_version' => $rule,
                    'eligible_lines' => $plan['eligible_lines'],
                    'skipped_lines' => $plan['skipped_lines'],
                    'strategy_version_id' => $strategyVersionId,
                    'strategy_used_default' => $plan['strategy_used_default'],
                    'strategy_fallback_reason' => $plan['strategy_fallback_reason'] ?? null,
                    'replayed' => false,
                ];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($key === null) {
                throw $exception;
            }

            $existing = InboundTaskCommand::query()->where('idempotency_key', $key)->first();

            if ($existing === null) {
                throw $exception;
            }

            return $this->replayAggregateCommand($existing, $actor, $warehouseId, $ruleVersionId);
        }
    }

    /**
     * @return array{tasks: Collection<int, InboundTask>, rule_version: InboundTaskRuleVersion, eligible_lines: int, skipped_lines: int, replayed: bool, strategy_version_id: int|null, strategy_used_default: bool, strategy_fallback_reason: string|null}
     */
    private function replayAggregateCommand(
        InboundTaskCommand $command,
        User $actor,
        ?int $warehouseId,
        ?int $ruleVersionId,
    ): array {
        $storedWarehouseId = $command->warehouse_id === null ? null : (int) $command->warehouse_id;
        $storedRuleVersionId = $command->requested_rule_version_id === null
            ? null
            : (int) $command->requested_rule_version_id;

        if ($command->command !== 'aggregate'
            || $command->actor_id !== $actor->getKey()
            || $storedWarehouseId !== $warehouseId
            || $storedRuleVersionId !== $ruleVersionId) {
            throw new BusinessRuleException('幂等键已用于不同的入库任务聚合请求');
        }

        $rule = InboundTaskRuleVersion::query()->findOrFail($command->resolved_rule_version_id);
        $rawTaskIds = $command->result['task_ids'] ?? [];
        $taskIds = is_array($rawTaskIds)
            ? array_values(array_map(static fn (mixed $id): int => (int) $id, $rawTaskIds))
            : [];
        /** @var Collection<int, InboundTask> $tasks */
        $tasks = InboundTask::query()->whereIn('id', $taskIds)->orderBy('id')->get();

        return [
            'tasks' => $tasks,
            'rule_version' => $rule,
            'eligible_lines' => (int) ($command->result['eligible_lines'] ?? 0),
            'skipped_lines' => (int) ($command->result['skipped_lines'] ?? 0),
            'strategy_version_id' => isset($command->result['strategy_version_id'])
                ? (int) $command->result['strategy_version_id']
                : null,
            'strategy_used_default' => ! isset($command->result['strategy_version_id']),
            'strategy_fallback_reason' => null,
            'replayed' => true,
        ];
    }

    /**
     * 显式拆分：记录每个来源明细的计划数量并校验来源可分配总量；幂等键回放返回同一任务。
     *
     * @param  array<string, mixed>  $data
     */
    public function createSplit(User $actor, array $data): InboundTask
    {
        $this->assertPermission($actor, 'inbound.task.create');

        $warehouseId = (int) ($data['warehouse_id'] ?? 0);

        if ($warehouseId === 0) {
            throw new BusinessRuleException('必须指定仓库');
        }

        WarehouseAccess::assert($actor, $warehouseId);

        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));

        if ($idempotencyKey === '') {
            throw new BusinessRuleException('显式拆分必须提供幂等键');
        }

        $rawSources = $data['sources'] ?? [];

        if (! is_array($rawSources) || $rawSources === []) {
            throw new BusinessRuleException('显式拆分至少需要一个来源明细');
        }

        /** @var array<int, string> $requested */
        $requested = [];

        foreach ($rawSources as $raw) {
            if (! is_array($raw)) {
                throw new BusinessRuleException('来源明细格式无效');
            }

            $lineId = (int) ($raw['document_line_id'] ?? 0);
            $quantity = Quantity::normalize((string) ($raw['quantity'] ?? '0'));

            if ($lineId <= 0 || ! Quantity::isPositive($quantity)) {
                throw new BusinessRuleException('来源明细与拆分数量必须有效且大于 0');
            }

            $requested[$lineId] = Quantity::add($requested[$lineId] ?? '0.000', $quantity);
        }

        $ruleVersionId = isset($data['rule_version_id'])
            ? (int) $data['rule_version_id']
            : null;
        $rule = $this->rules->resolve($ruleVersionId);
        $remark = isset($data['remark']) ? (string) $data['remark'] : null;

        try {
            return DB::transaction(function () use ($actor, $warehouseId, $idempotencyKey, $requested, $rule, $remark): InboundTask {
                $existing = InboundTask::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->assertSameSplitRequest($existing, $actor, $warehouseId, $requested);

                    return $existing;
                }

                $documentIds = DocumentLine::query()
                    ->whereIn('id', array_keys($requested))
                    ->pluck('document_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                if ($documentIds === []) {
                    throw new BusinessRuleException('来源明细不存在');
                }

                /** @var Collection<int, Document> $documents */
                $documents = Document::query()
                    ->whereIn('id', $documentIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                /** @var Collection<int, DocumentLine> $lockedLines */
                $lockedLines = DocumentLine::query()
                    ->with(['item'])
                    ->whereIn('id', array_keys($requested))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($lockedLines->count() !== count($requested)) {
                    throw new BusinessRuleException('来源明细不存在');
                }

                $existing = InboundTask::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $this->assertSameSplitRequest($existing, $actor, $warehouseId, $requested);

                    return $existing;
                }

                $usage = $this->allocationUsage(array_map('intval', array_keys($requested)), true);

                $groupKey = null;
                $grouping = [];
                $sources = [];
                $planned = '0.000';
                $groupFields = $this->groupFields($rule);

                foreach ($lockedLines as $line) {
                    $quantity = $requested[$line->getKey()] ?? null;

                    if ($quantity === null) {
                        continue;
                    }

                    $document = $documents->get($line->document_id);

                    if (! $document instanceof Document) {
                        throw new BusinessRuleException('来源单据不存在');
                    }

                    $this->assertSourceEligible($document, $rule);

                    if ($document->warehouse_id !== $warehouseId) {
                        throw new BusinessRuleException('来源明细不属于指定仓库');
                    }

                    $lineQuantity = $line->quantity === null ? '0.000' : Quantity::normalize((string) $line->quantity);

                    if (! Quantity::isPositive($lineQuantity)) {
                        throw new BusinessRuleException('来源明细数量无效');
                    }

                    $available = $this->availableForLine($line, $lineQuantity, $usage);

                    if (Quantity::compare($quantity, $available) > 0) {
                        throw new BusinessRuleException('拆分数量超过来源明细可分配数量', [
                            'sources' => ['来源明细 '.$line->getKey().' 的可分配数量为 '.$available],
                        ]);
                    }

                    $lineGrouping = $this->groupingFor($document, $line, $groupFields);
                    $lineGroupKey = $this->groupKey($document->warehouse_id, $lineGrouping);

                    if ($groupKey === null) {
                        $groupKey = $lineGroupKey;
                        $grouping = $lineGrouping;
                    } elseif ($groupKey !== $lineGroupKey) {
                        throw new BusinessRuleException('显式拆分只能包含同一聚合规则边界内的来源明细');
                    }

                    $sources[] = [
                        'document' => $document,
                        'line' => $line,
                        'quantity' => $quantity,
                    ];
                    $planned = Quantity::add($planned, $quantity);
                }

                $maxQuantity = $this->maxPlannedQuantity($rule);

                if ($maxQuantity !== null && Quantity::compare($planned, $maxQuantity) > 0) {
                    throw new BusinessRuleException('拆分任务计划数量超过聚合规则上限');
                }

                if ($groupKey === null || $sources === []) {
                    throw new BusinessRuleException('显式拆分没有可用的来源明细');
                }

                return $this->persistTask(
                    $actor,
                    $rule,
                    InboundTaskOrigin::ExplicitSplit,
                    $idempotencyKey,
                    $remark,
                    [
                        'warehouse_id' => $warehouseId,
                        'group_key' => $groupKey,
                        'grouping' => $grouping,
                        'planned_quantity' => $planned,
                        'sources' => $sources,
                    ],
                );
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = InboundTask::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertSameSplitRequest($existing, $actor, $warehouseId, $requested);

            return $existing;
        }
    }

    /**
     * 将任务分配给有目标仓授权且可接单的操作员；未指定操作员时按活动任务量最少、用户 ID 最小的稳定顺序选择。
     * 已分配任务重复调用保持幂等，不会因队列重放而改变执行人。
     */
    public function assign(
        User $actor,
        InboundTask $task,
        ?int $userId = null,
        ?AgentExecutionGrant $grant = null,
    ): InboundTask {
        $this->assertPermission($actor, 'inbound.task.assign', $grant);
        WarehouseAccess::assert($actor, $task->warehouse_id);

        return DB::transaction(function () use ($actor, $task, $userId): InboundTask {
            $locked = InboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->isActive()) {
                throw new BusinessRuleException('任务已结束，不能分配');
            }

            if ($locked->assigned_to !== null) {
                if ($userId === null || $userId === $locked->assigned_to) {
                    return $locked;
                }

                throw new BusinessRuleException('任务已分配给其他操作员');
            }

            $method = 'load_balanced';
            $workloads = [];

            if ($userId !== null) {
                $operator = User::query()->with(['role.permissions', 'warehouses'])->find($userId);

                if (! $operator instanceof User) {
                    throw new BusinessRuleException('操作员不存在');
                }

                $this->assertEligibleOperator($operator, $locked->warehouse_id);
                $method = 'explicit';
                $eligibleIds = [$operator->getKey()];
                $workloadBefore = $this->activeWorkloads()[$operator->getKey()] ?? 0;
            } else {
                $candidates = $this->eligibleOperators($locked->warehouse_id);

                if ($candidates->isEmpty()) {
                    throw new BusinessRuleException('没有可接单的操作员');
                }

                $candidateIds = array_values($candidates
                    ->map(static fn (User $user): int => (int) $user->getKey())
                    ->all());

                // 以稳定顺序锁定候选操作员，串行化同仓并发分配，再读取当前活动工作量。
                User::query()->whereIn('id', $candidateIds)->orderBy('id')->lockForUpdate()->get(['id']);
                $workloads = $this->activeWorkloads($candidateIds, true);
                $candidates = $candidates
                    ->sortBy(static fn (User $user): array => [
                        $workloads[$user->getKey()] ?? 0,
                        $user->getKey(),
                    ])
                    ->values();

                /** @var User|null $operator */
                $operator = $candidates->first();

                if (! $operator instanceof User) {
                    throw new BusinessRuleException('没有可接单的操作员');
                }

                $eligibleIds = $candidates->map(static fn (User $user): int => (int) $user->getKey())->all();
                $workloadBefore = $workloads[$operator->getKey()] ?? 0;
            }

            $locked->update([
                'assigned_to' => $operator->getKey(),
                'assigned_by' => $actor->getKey(),
                'assigned_at' => now(),
                'status' => InboundTaskStatus::Assigned,
            ]);

            InboundTaskEvent::query()->create([
                'inbound_task_id' => $locked->getKey(),
                'event_type' => 'assigned',
                'quantity' => null,
                'actor_id' => $actor->getKey(),
                'actor_type' => 'user',
                'idempotency_key' => null,
                'payload' => [
                    'assignee_id' => $operator->getKey(),
                    'method' => $method,
                    'workload_before' => $workloadBefore,
                    'eligible_user_ids' => $eligibleIds,
                    'stable_order' => 'active_task_count_then_id',
                ],
                'created_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * 登记部分或全部完成；完成数量按来源分配顺序扣减并保留事件历史，幂等键重放不重复计数。
     */
    public function progress(User $actor, InboundTask $task, string $quantity, string $idempotencyKey): InboundTask
    {
        $this->assertPermission($actor, 'inbound.task.execute');
        WarehouseAccess::assert($actor, $task->warehouse_id);
        $key = trim($idempotencyKey);

        if ($key === '') {
            throw new BusinessRuleException('登记任务进度必须提供幂等键');
        }

        $normalized = Quantity::normalize($quantity);

        if (! Quantity::isPositive($normalized)) {
            throw new BusinessRuleException('完成数量必须大于 0');
        }

        return DB::transaction(function () use ($actor, $task, $normalized, $key): InboundTask {
            $locked = InboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
            $existing = InboundTaskEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();

            if ($existing !== null) {
                if ($existing->inbound_task_id !== $locked->getKey()
                    || $existing->event_type !== 'progress_recorded'
                    || $existing->actor_id !== $actor->getKey()
                    || Quantity::compare((string) $existing->quantity, $normalized) !== 0) {
                    throw new BusinessRuleException('幂等键已用于不同的任务进度请求');
                }

                return $locked;
            }

            if (! $locked->status->isActive()) {
                throw new BusinessRuleException('任务已结束，不能登记进度');
            }

            if ($locked->assigned_to === null) {
                throw new BusinessRuleException('任务尚未分配，不能登记进度');
            }

            if ($locked->assigned_to !== $actor->getKey() && ! $actor->hasPermission('inbound.task.assign')) {
                throw new AuthorizationException('只有被分配的操作员可以登记任务进度');
            }

            if (Quantity::compare($normalized, (string) $locked->remaining_quantity) > 0) {
                throw new BusinessRuleException('完成数量不能超过任务剩余数量');
            }

            $statusBefore = $locked->status;
            $sources = InboundTaskSource::query()
                ->where('inbound_task_id', $locked->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $left = $normalized;

            foreach ($sources as $source) {
                if (! Quantity::isPositive($left)) {
                    break;
                }

                $sourceRemaining = (string) $source->remaining_quantity;

                if (! Quantity::isPositive($sourceRemaining)) {
                    continue;
                }

                $take = Quantity::compare($sourceRemaining, $left) <= 0 ? $sourceRemaining : $left;
                $source->update([
                    'completed_quantity' => Quantity::add((string) $source->completed_quantity, $take),
                    'remaining_quantity' => Quantity::sub($sourceRemaining, $take),
                ]);
                $left = Quantity::sub($left, $take);
            }

            if (Quantity::isPositive($left)) {
                throw new BusinessRuleException('任务来源剩余数量不足以登记本次完成数量');
            }

            $remainingAfter = Quantity::sub((string) $locked->remaining_quantity, $normalized);
            $completedAfter = Quantity::add((string) $locked->completed_quantity, $normalized);
            $statusAfter = Quantity::isPositive($remainingAfter)
                ? InboundTaskStatus::PartiallyCompleted
                : InboundTaskStatus::Completed;

            $locked->update([
                'completed_quantity' => $completedAfter,
                'remaining_quantity' => $remainingAfter,
                'status' => $statusAfter,
                'completed_at' => $statusAfter === InboundTaskStatus::Completed ? now() : null,
            ]);

            InboundTaskEvent::query()->create([
                'inbound_task_id' => $locked->getKey(),
                'event_type' => 'progress_recorded',
                'quantity' => $normalized,
                'actor_id' => $actor->getKey(),
                'actor_type' => 'user',
                'idempotency_key' => $key,
                'payload' => [
                    'status_before' => $statusBefore->value,
                    'status_after' => $statusAfter->value,
                    'completed_after' => $completedAfter,
                    'remaining_after' => $remainingAfter,
                ],
                'created_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * 取消任务：保留已完成数量，未完成部分转为取消数量并释放来源占用；重复取消保持幂等。
     */
    public function cancel(User $actor, InboundTask $task, ?string $reason = null, ?string $idempotencyKey = null): InboundTask
    {
        $this->assertPermission($actor, 'inbound.task.cancel');
        WarehouseAccess::assert($actor, $task->warehouse_id);

        return DB::transaction(function () use ($actor, $task, $reason, $idempotencyKey): InboundTask {
            $locked = InboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
            $key = $idempotencyKey === null ? null : trim($idempotencyKey);
            $key = $key === '' ? null : $key;

            if ($key !== null) {
                $existing = InboundTaskEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();

                if ($existing !== null) {
                    if ($existing->inbound_task_id !== $locked->getKey()
                        || $existing->event_type !== 'cancelled'
                        || $existing->actor_id !== $actor->getKey()) {
                        throw new BusinessRuleException('幂等键已用于其他任务操作');
                    }

                    return $locked;
                }
            }

            if ($locked->status === InboundTaskStatus::Cancelled) {
                if ($key !== null) {
                    InboundTaskEvent::query()->create([
                        'inbound_task_id' => $locked->getKey(),
                        'event_type' => 'cancelled',
                        'quantity' => '0.000',
                        'actor_id' => $actor->getKey(),
                        'actor_type' => 'user',
                        'idempotency_key' => $key,
                        'payload' => [
                            'scope' => 'task',
                            'reason' => $reason,
                            'status_before' => 'cancelled',
                            'status_after' => 'cancelled',
                            'completed_quantity' => (string) $locked->completed_quantity,
                            'noop' => true,
                        ],
                        'created_at' => now(),
                    ]);
                }

                return $locked;
            }

            if ($locked->status === InboundTaskStatus::Completed) {
                throw new BusinessRuleException('已完成的任务不能取消');
            }

            $this->cancelRemaining($locked, $actor, $reason, $key, 'task');

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * 来源入库单作废时，取消引用该单据的未完成数量并保留已完成执行历史。
     */
    public function cancelForSourceDocument(int $documentId, User $actor, string $reason): int
    {
        return DB::transaction(function () use ($documentId, $actor, $reason): int {
            $tasks = InboundTask::query()
                ->whereIn('status', InboundTaskStatus::activeValues())
                ->whereHas('sources', static fn ($query) => $query->where('document_id', $documentId))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $affected = 0;

            foreach ($tasks as $task) {
                $sources = InboundTaskSource::query()
                    ->where('inbound_task_id', $task->getKey())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $cancelled = '0.000';

                foreach ($sources as $source) {
                    if ($source->document_id !== $documentId) {
                        continue;
                    }

                    $remaining = (string) $source->remaining_quantity;

                    if (! Quantity::isPositive($remaining)) {
                        continue;
                    }

                    $source->update([
                        'cancelled_quantity' => Quantity::add((string) $source->cancelled_quantity, $remaining),
                        'remaining_quantity' => '0.000',
                    ]);
                    $cancelled = Quantity::add($cancelled, $remaining);
                }

                if (! Quantity::isPositive($cancelled)) {
                    continue;
                }

                $remainingAfter = Quantity::sub((string) $task->remaining_quantity, $cancelled);
                $cancelledAfter = Quantity::add((string) $task->cancelled_quantity, $cancelled);
                $statusAfter = Quantity::isPositive($remainingAfter)
                    ? $task->status
                    : InboundTaskStatus::Cancelled;
                $attributes = [
                    'remaining_quantity' => $remainingAfter,
                    'cancelled_quantity' => $cancelledAfter,
                    'status' => $statusAfter,
                ];

                if ($statusAfter === InboundTaskStatus::Cancelled) {
                    $attributes['cancelled_by'] = $actor->getKey();
                    $attributes['cancelled_at'] = now();
                    $attributes['cancel_reason'] = $reason;
                }

                $task->update($attributes);

                InboundTaskEvent::query()->create([
                    'inbound_task_id' => $task->getKey(),
                    'event_type' => 'cancelled',
                    'quantity' => $cancelled,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => null,
                    'payload' => [
                        'scope' => 'source_document',
                        'source_document_id' => $documentId,
                        'reason' => $reason,
                        'completed_quantity' => (string) $task->completed_quantity,
                        'status_after' => $statusAfter->value,
                        'remaining_after' => $remainingAfter,
                    ],
                    'created_at' => now(),
                ]);

                $this->audit->record($actor, 'inbound.task.cancel', $task, [
                    'task_no' => $task->task_no,
                    'source' => 'source_document_void',
                    'source_document_id' => $documentId,
                    'cancelled_quantity' => $cancelled,
                    'completed_quantity' => (string) $task->completed_quantity,
                ]);

                $affected++;
            }

            return $affected;
        }, attempts: 3);
    }

    /**
     * 只读建议：返回按当前规则将生成的任务分组与未分配任务的分配建议，不产生任何写入。
     *
     * @return array{rule_version: InboundTaskRuleVersion, proposed_tasks: list<array<string, mixed>>, assignment_suggestions: list<array<string, mixed>>, strategy_version_id: int|null, strategy_used_default: bool, strategy_fallback_reason: string|null}
     */
    public function suggest(
        User $actor,
        ?int $warehouseId = null,
        ?int $ruleVersionId = null,
        ?AgentExecutionGrant $grant = null,
    ): array {
        $this->assertPermission($actor, 'inbound.task.view', $grant);
        $rule = $this->rules->resolve($ruleVersionId);
        $warehouseIds = $this->scopeWarehouseIds($actor, $warehouseId);
        $plan = $this->plan($rule, $warehouseIds, false);
        $proposed = [];

        foreach ($plan['chunks'] as $chunk) {
            $proposed[] = [
                'warehouse_id' => $chunk['warehouse_id'],
                'group_key' => $chunk['group_key'],
                'grouping' => $chunk['grouping'],
                'planned_quantity' => $chunk['planned_quantity'],
                'sources' => array_map(static fn (array $source): array => [
                    'document_id' => $source['document']->getKey(),
                    'document_no' => $source['document']->doc_no,
                    'document_line_id' => $source['line']->getKey(),
                    'item_id' => $source['line']->item_id,
                    'lot_id' => $source['line']->lot_id,
                    'location_id' => $source['line']->location_id,
                    'quantity' => $source['quantity'],
                ], $chunk['sources']),
            ];
        }

        $tasksQuery = InboundTask::query()
            ->where('status', InboundTaskStatus::Pending->value)
            ->whereNull('assigned_to')
            ->orderBy('id');

        if ($warehouseIds !== null) {
            $tasksQuery->whereIn('warehouse_id', $warehouseIds);
        }

        /** @var Collection<int, InboundTask> $pendingTasks */
        $pendingTasks = $tasksQuery->get();
        $simulatedWorkloads = $this->activeWorkloads();
        $assignmentSuggestions = [];
        /** @var array<int, Collection<int, User>> $operatorsByWarehouse */
        $operatorsByWarehouse = [];

        foreach ($pendingTasks as $pendingTask) {
            $candidates = ($operatorsByWarehouse[$pendingTask->warehouse_id] ??= $this->eligibleOperators($pendingTask->warehouse_id))
                ->sortBy(static fn (User $user): array => [
                    $simulatedWorkloads[$user->getKey()] ?? 0,
                    $user->getKey(),
                ])
                ->values();
            /** @var User|null $chosen */
            $chosen = $candidates->first();

            if (! $chosen instanceof User) {
                $assignmentSuggestions[] = [
                    'task_id' => $pendingTask->getKey(),
                    'task_no' => $pendingTask->task_no,
                    'warehouse_id' => $pendingTask->warehouse_id,
                    'proposed_user_id' => null,
                    'proposed_user_name' => null,
                    'workload_before' => null,
                    'candidate_user_ids' => [],
                    'reason' => '没有可接单的操作员',
                ];

                continue;
            }

            $workloadBefore = $simulatedWorkloads[$chosen->getKey()] ?? 0;
            $simulatedWorkloads[$chosen->getKey()] = $workloadBefore + 1;
            $assignmentSuggestions[] = [
                'task_id' => $pendingTask->getKey(),
                'task_no' => $pendingTask->task_no,
                'warehouse_id' => $pendingTask->warehouse_id,
                'proposed_user_id' => $chosen->getKey(),
                'proposed_user_name' => $chosen->name,
                'workload_before' => $workloadBefore,
                'candidate_user_ids' => $candidates->map(static fn (User $user): int => (int) $user->getKey())->all(),
                'reason' => null,
            ];
        }

        return [
            'rule_version' => $rule,
            'proposed_tasks' => $proposed,
            'assignment_suggestions' => $assignmentSuggestions,
            'strategy_version_id' => $plan['strategy_version_id'] ?? null,
            'strategy_used_default' => $plan['strategy_used_default'],
            'strategy_fallback_reason' => $plan['strategy_fallback_reason'] ?? null,
        ];
    }

    /**
     * @param  list<int>|null  $warehouseIds
     * @return array{chunks: list<array{warehouse_id: int, group_key: string, grouping: array<string, mixed>, planned_quantity: string, sources: list<array{document: Document, line: DocumentLine, quantity: string}>}>, eligible_lines: int, skipped_lines: int, strategy_version_id: int|null, strategy_used_default: bool, strategy_fallback_reason: string|null}
     */
    private function plan(InboundTaskRuleVersion $rule, ?array $warehouseIds, bool $lock): array
    {
        if ($warehouseIds === []) {
            return [
                'chunks' => [],
                'eligible_lines' => 0,
                'skipped_lines' => 0,
                'strategy_version_id' => null,
                'strategy_used_default' => true,
                'strategy_fallback_reason' => null,
            ];
        }

        $groupFields = $this->groupFields($rule);
        $eligibleBizTypes = $this->eligibleBizTypes($rule);
        $query = Document::query()
            ->where('doc_type', DocumentType::Inbound->value)
            ->where('status', DocumentStatus::Approved->value)
            ->where('is_opening', false)
            ->whereIn('biz_type', $eligibleBizTypes);

        if ($warehouseIds !== null) {
            $query->whereIn('warehouse_id', $warehouseIds);
        }

        $maxAge = $rule->rules['max_source_age_hours'] ?? null;

        if (is_int($maxAge)) {
            $query->where('approved_at', '>=', now()->subHours($maxAge));
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $documents = $query
            ->with(['lines.item'])
            ->orderBy('id')
            ->get();
        $lineIds = [];

        foreach ($documents as $document) {
            foreach ($document->lines as $line) {
                $lineIds[] = (int) $line->getKey();
            }
        }

        if ($lineIds === []) {
            return [
                'chunks' => [],
                'eligible_lines' => 0,
                'skipped_lines' => 0,
                'strategy_version_id' => null,
                'strategy_used_default' => true,
                'strategy_fallback_reason' => null,
            ];
        }

        $usage = $this->allocationUsage($lineIds, $lock);
        /** @var array<string, list<array{document: Document, line: DocumentLine, quantity: string}>> $grouped */
        $grouped = [];
        /** @var array<string, array{warehouse_id: int, grouping: array<string, mixed>}> $groupMeta */
        $groupMeta = [];
        $eligibleLines = 0;
        $skippedLines = 0;

        foreach ($documents as $document) {
            foreach ($document->lines->sortBy('id') as $line) {
                $lineQuantity = $line->quantity === null ? '0.000' : Quantity::normalize((string) $line->quantity);

                if (! Quantity::isPositive($lineQuantity)) {
                    continue;
                }

                if ($usage['has_active'][$line->getKey()] ?? false) {
                    $skippedLines++;

                    continue;
                }

                $available = $this->availableForLine($line, $lineQuantity, $usage);

                if (! Quantity::isPositive($available)) {
                    $skippedLines++;

                    continue;
                }

                $eligibleLines++;
                $grouping = $this->groupingFor($document, $line, $groupFields);
                $groupKey = $this->groupKey($document->warehouse_id, $grouping);
                $groupMeta[$groupKey] = [
                    'warehouse_id' => $document->warehouse_id,
                    'grouping' => $grouping,
                ];
                $grouped[$groupKey][] = [
                    'document' => $document,
                    'line' => $line,
                    'quantity' => $available,
                ];
            }
        }

        ksort($grouped);
        $maxQuantity = $this->maxPlannedQuantity($rule);
        $chunks = [];

        foreach ($grouped as $groupKey => $candidates) {
            $meta = $groupMeta[$groupKey];
            $chunks = array_merge($chunks, $this->chunksForGroup($groupKey, $meta, $candidates, $maxQuantity));
        }

        $strategyDecision = $this->applyStrategyToChunks($chunks, $warehouseIds);

        return [
            'chunks' => $strategyDecision['chunks'],
            'eligible_lines' => $eligibleLines,
            'skipped_lines' => $skippedLines,
            'strategy_version_id' => $strategyDecision['strategy_version_id'],
            'strategy_used_default' => $strategyDecision['used_default'],
            'strategy_fallback_reason' => $strategyDecision['fallback_reason'],
        ];
    }

    /**
     * @param  list<array{warehouse_id: int, group_key: string, grouping: array<string, mixed>, planned_quantity: string, sources: list<array{document: Document, line: DocumentLine, quantity: string}>}>  $chunks
     * @param  list<int>|null  $warehouseIds
     * @return array{chunks: list<array{warehouse_id: int, group_key: string, grouping: array<string, mixed>, planned_quantity: string, sources: list<array{document: Document, line: DocumentLine, quantity: string}>}>, strategy_version_id: int|null, used_default: bool, fallback_reason: string|null}
     */
    private function applyStrategyToChunks(array $chunks, ?array $warehouseIds): array
    {
        if ($chunks === []) {
            return ['chunks' => [], 'strategy_version_id' => null, 'used_default' => true, 'fallback_reason' => null];
        }

        $candidates = [];

        foreach ($chunks as $chunk) {
            $grouping = $chunk['grouping'];
            $candidate = [
                'warehouse_id' => (int) $chunk['warehouse_id'],
                'planned_quantity' => (string) $chunk['planned_quantity'],
                'source_count' => count($chunk['sources']),
                'group_key' => (string) $chunk['group_key'],
            ];

            foreach (['biz_type', 'partner_id', 'item_category_id', 'item_id', 'lot_id', 'location_id', 'document_id', 'document_line_id'] as $field) {
                if (array_key_exists($field, $grouping) && is_scalar($grouping[$field])) {
                    $candidate[$field] = in_array($field, ['biz_type'], true)
                        ? (string) $grouping[$field]
                        : (int) $grouping[$field];
                } else {
                    $candidate[$field] = null;
                }
            }

            $candidates[] = $candidate;
        }

        $context = [
            'warehouse_id' => $warehouseIds !== null && count($warehouseIds) === 1 ? (int) $warehouseIds[0] : null,
        ];
        $decision = $this->strategies->runtimeDecision(StrategyType::InboundAggregation, $context, $candidates);
        $orderedChunks = [];

        foreach ($decision['selected'] as $selected) {
            $orderedChunks[] = $chunks[$selected['index']];
        }

        return [
            'chunks' => $orderedChunks,
            'strategy_version_id' => $decision['strategy_version_id'],
            'used_default' => $decision['used_default'],
            'fallback_reason' => $decision['fallback_reason'],
        ];
    }

    /**
     * @param  array{warehouse_id: int, grouping: array<string, mixed>}  $meta
     * @param  list<array{document: Document, line: DocumentLine, quantity: string}>  $candidates
     * @return list<array{warehouse_id: int, group_key: string, grouping: array<string, mixed>, planned_quantity: string, sources: list<array{document: Document, line: DocumentLine, quantity: string}>}>
     */
    private function chunksForGroup(string $groupKey, array $meta, array $candidates, ?string $maxQuantity): array
    {
        if ($maxQuantity === null) {
            $sources = [];
            $planned = '0.000';

            foreach ($candidates as $candidate) {
                $sources[] = [
                    'document' => $candidate['document'],
                    'line' => $candidate['line'],
                    'quantity' => $candidate['quantity'],
                ];
                $planned = Quantity::add($planned, $candidate['quantity']);
            }

            return [[
                'warehouse_id' => $meta['warehouse_id'],
                'group_key' => $groupKey,
                'grouping' => $meta['grouping'],
                'planned_quantity' => $planned,
                'sources' => $sources,
            ]];
        }

        $chunks = [];
        $currentSources = [];
        $currentTotal = '0.000';

        foreach ($candidates as $candidate) {
            $left = $candidate['quantity'];

            while (Quantity::isPositive($left)) {
                if (Quantity::compare($currentTotal, $maxQuantity) >= 0) {
                    $chunks[] = $this->makeChunk($groupKey, $meta, $currentSources, $currentTotal);
                    $currentSources = [];
                    $currentTotal = '0.000';
                }

                $space = Quantity::sub($maxQuantity, $currentTotal);
                $take = Quantity::compare($left, $space) <= 0 ? $left : $space;
                $currentSources[] = [
                    'document' => $candidate['document'],
                    'line' => $candidate['line'],
                    'quantity' => $take,
                ];
                $currentTotal = Quantity::add($currentTotal, $take);
                $left = Quantity::sub($left, $take);
            }
        }

        if ($currentSources !== []) {
            $chunks[] = $this->makeChunk($groupKey, $meta, $currentSources, $currentTotal);
        }

        return $chunks;
    }

    /**
     * @param  array{warehouse_id: int, grouping: array<string, mixed>}  $meta
     * @param  list<array{document: Document, line: DocumentLine, quantity: string}>  $sources
     * @return array{warehouse_id: int, group_key: string, grouping: array<string, mixed>, planned_quantity: string, sources: list<array{document: Document, line: DocumentLine, quantity: string}>}
     */
    private function makeChunk(string $groupKey, array $meta, array $sources, string $planned): array
    {
        return [
            'warehouse_id' => $meta['warehouse_id'],
            'group_key' => $groupKey,
            'grouping' => $meta['grouping'],
            'planned_quantity' => $planned,
            'sources' => $sources,
        ];
    }

    /**
     * @param  array{warehouse_id: int, group_key: string, grouping: array<string, mixed>, planned_quantity: string, sources: list<array{document: Document, line: DocumentLine, quantity: string}>}  $chunk
     */
    private function persistTask(
        User $actor,
        InboundTaskRuleVersion $rule,
        InboundTaskOrigin $origin,
        ?string $idempotencyKey,
        ?string $remark,
        array $chunk,
        ?int $strategyVersionId = null,
    ): InboundTask {
        $task = InboundTask::query()->create([
            'task_no' => $this->numbers->next(),
            'warehouse_id' => $chunk['warehouse_id'],
            'status' => InboundTaskStatus::Pending,
            'rule_version_id' => $rule->getKey(),
            'strategy_version_id' => $strategyVersionId,
            'origin' => $origin,
            'group_key' => $chunk['group_key'],
            'grouping' => $chunk['grouping'],
            'idempotency_key' => $idempotencyKey,
            'planned_quantity' => $chunk['planned_quantity'],
            'completed_quantity' => '0.000',
            'cancelled_quantity' => '0.000',
            'remaining_quantity' => $chunk['planned_quantity'],
            'remark' => $remark,
            'created_by' => $actor->getKey(),
        ]);

        foreach ($chunk['sources'] as $source) {
            $task->sources()->create([
                'document_id' => $source['document']->getKey(),
                'document_line_id' => $source['line']->getKey(),
                'warehouse_id' => $chunk['warehouse_id'],
                'item_id' => $source['line']->item_id,
                'lot_id' => $source['line']->lot_id,
                'location_id' => $source['line']->location_id,
                'planned_quantity' => $source['quantity'],
                'completed_quantity' => '0.000',
                'cancelled_quantity' => '0.000',
                'remaining_quantity' => $source['quantity'],
            ]);
        }

        InboundTaskEvent::query()->create([
            'inbound_task_id' => $task->getKey(),
            'event_type' => 'created',
            'quantity' => $chunk['planned_quantity'],
            'actor_id' => $actor->getKey(),
            'actor_type' => 'user',
            'idempotency_key' => null,
            'payload' => [
                'origin' => $origin->value,
                'rule_version_id' => $rule->getKey(),
                'rule_version' => $rule->version,
                'grouping' => $chunk['grouping'],
                'source_count' => count($chunk['sources']),
                'source_document_ids' => array_values(array_unique(array_map(
                    static fn (array $source): int => (int) $source['document']->getKey(),
                    $chunk['sources'],
                ))),
            ],
            'created_at' => now(),
        ]);

        return $task;
    }

    /**
     * @param  array<int, string>  $requested
     */
    private function assertSameSplitRequest(
        InboundTask $existing,
        User $actor,
        int $warehouseId,
        array $requested,
    ): void {
        if ($existing->created_by !== $actor->getKey()
            || $existing->warehouse_id !== $warehouseId
            || $existing->origin !== InboundTaskOrigin::ExplicitSplit) {
            throw new BusinessRuleException('幂等键已用于不同的任务创建请求');
        }

        $existingSources = [];

        foreach ($existing->sources()->get() as $source) {
            $existingSources[$source->document_line_id] = (string) $source->planned_quantity;
        }

        if (count($existingSources) !== count($requested)) {
            throw new BusinessRuleException('幂等键已用于不同的任务创建请求');
        }

        foreach ($requested as $lineId => $quantity) {
            if (! isset($existingSources[$lineId])
                || Quantity::compare($existingSources[$lineId], $quantity) !== 0) {
                throw new BusinessRuleException('幂等键已用于不同的任务创建请求');
            }
        }
    }

    private function cancelRemaining(
        InboundTask $task,
        User $actor,
        ?string $reason,
        ?string $idempotencyKey,
        string $scope,
    ): void {
        $remainingBefore = (string) $task->remaining_quantity;
        $sources = InboundTaskSource::query()
            ->where('inbound_task_id', $task->getKey())
            ->where('remaining_quantity', '>', 0)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($sources as $source) {
            $remaining = (string) $source->remaining_quantity;
            $source->update([
                'cancelled_quantity' => Quantity::add((string) $source->cancelled_quantity, $remaining),
                'remaining_quantity' => '0.000',
            ]);
        }

        $statusBefore = $task->status;
        $task->update([
            'cancelled_quantity' => Quantity::add((string) $task->cancelled_quantity, $remainingBefore),
            'remaining_quantity' => '0.000',
            'status' => InboundTaskStatus::Cancelled,
            'cancelled_by' => $actor->getKey(),
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
        ]);

        InboundTaskEvent::query()->create([
            'inbound_task_id' => $task->getKey(),
            'event_type' => 'cancelled',
            'quantity' => $remainingBefore,
            'actor_id' => $actor->getKey(),
            'actor_type' => 'user',
            'idempotency_key' => $idempotencyKey,
            'payload' => [
                'scope' => $scope,
                'reason' => $reason,
                'status_before' => $statusBefore->value,
                'completed_quantity' => (string) $task->completed_quantity,
            ],
            'created_at' => now(),
        ]);
    }

    /**
     * @param  list<int>  $lineIds
     * @return array{completed: array<int, string>, active_remaining: array<int, string>, has_active: array<int, bool>}
     */
    private function allocationUsage(array $lineIds, bool $lock): array
    {
        /** @var array<int, string> $completed */
        $completed = [];
        /** @var array<int, string> $activeRemaining */
        $activeRemaining = [];
        /** @var array<int, bool> $hasActive */
        $hasActive = [];

        if ($lineIds === []) {
            return ['completed' => $completed, 'active_remaining' => $activeRemaining, 'has_active' => $hasActive];
        }

        $query = DB::table('inbound_task_sources')
            ->join('inbound_tasks', 'inbound_tasks.id', '=', 'inbound_task_sources.inbound_task_id')
            ->whereIn('inbound_task_sources.document_line_id', $lineIds)
            ->select([
                'inbound_task_sources.document_line_id',
                'inbound_task_sources.completed_quantity',
                'inbound_task_sources.remaining_quantity',
                'inbound_tasks.status as task_status',
            ]);

        if ($lock) {
            $query->lockForUpdate();
        }

        $activeStatuses = InboundTaskStatus::activeValues();

        foreach ($query->get() as $row) {
            $data = (array) $row;
            $lineId = (int) ($data['document_line_id'] ?? 0);
            $completed[$lineId] = Quantity::add(
                $completed[$lineId] ?? '0.000',
                Quantity::normalize((string) ($data['completed_quantity'] ?? '0')),
            );

            if (in_array((string) ($data['task_status'] ?? ''), $activeStatuses, true)) {
                $hasActive[$lineId] = true;
                $activeRemaining[$lineId] = Quantity::add(
                    $activeRemaining[$lineId] ?? '0.000',
                    Quantity::normalize((string) ($data['remaining_quantity'] ?? '0')),
                );
            }
        }

        return [
            'completed' => $completed,
            'active_remaining' => $activeRemaining,
            'has_active' => $hasActive,
        ];
    }

    /**
     * @param  array{completed: array<int, string>, active_remaining: array<int, string>, has_active: array<int, bool>}  $usage
     */
    private function availableForLine(DocumentLine $line, string $lineQuantity, array $usage): string
    {
        $completed = $usage['completed'][$line->getKey()] ?? '0.000';
        $activeRemaining = $usage['active_remaining'][$line->getKey()] ?? '0.000';

        return Quantity::sub($lineQuantity, Quantity::add($completed, $activeRemaining));
    }

    /**
     * @return list<string>
     */
    private function groupFields(InboundTaskRuleVersion $rule): array
    {
        $fields = $rule->rules['group_by'] ?? [];

        if (! is_array($fields)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $field): string => (string) $field, $fields));
    }

    /**
     * @return list<string>
     */
    private function eligibleBizTypes(InboundTaskRuleVersion $rule): array
    {
        $types = $rule->rules['eligible_biz_types'] ?? [];

        if (! is_array($types)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $type): string => (string) $type, $types));
    }

    private function maxPlannedQuantity(InboundTaskRuleVersion $rule): ?string
    {
        $max = $rule->rules['max_planned_quantity'] ?? null;

        return is_string($max) && Quantity::isPositive($max) ? $max : null;
    }

    /**
     * @param  list<string>  $groupFields
     * @return array<string, mixed>
     */
    private function groupingFor(Document $document, DocumentLine $line, array $groupFields): array
    {
        $grouping = [];

        foreach ($groupFields as $field) {
            $grouping[$field] = match ($field) {
                'biz_type' => $document->biz_type?->value,
                'partner_id' => $document->partner_id,
                'item_category_id' => $line->item->category_id,
                'item_id' => $line->item_id,
                'lot_id' => $line->lot_id,
                'location_id' => $line->location_id,
                'document_id' => $document->getKey(),
                'document_line_id' => $line->getKey(),
                default => null,
            };
        }

        return $grouping;
    }

    /**
     * @param  array<string, mixed>  $grouping
     */
    private function groupKey(int $warehouseId, array $grouping): string
    {
        return hash('sha256', json_encode([
            'warehouse_id' => $warehouseId,
            'grouping' => $grouping,
        ], JSON_THROW_ON_ERROR));
    }

    private function assertSourceEligible(Document $document, InboundTaskRuleVersion $rule): void
    {
        if ($document->doc_type !== DocumentType::Inbound
            || $document->status !== DocumentStatus::Approved
            || $document->is_opening) {
            throw new BusinessRuleException('来源单据不符合入库任务前置状态');
        }

        if (! in_array($document->biz_type?->value, $this->eligibleBizTypes($rule), true)) {
            throw new BusinessRuleException('来源单据业务类型不在聚合规则允许范围内');
        }

        $maxAge = $rule->rules['max_source_age_hours'] ?? null;

        if (is_int($maxAge)
            && ($document->approved_at === null || $document->approved_at->lt(now()->subHours($maxAge)))) {
            throw new BusinessRuleException('来源单据超出聚合规则的时间窗口');
        }
    }

    /**
     * @return list<int>|null
     */
    private function scopeWarehouseIds(User $actor, ?int $warehouseId): ?array
    {
        if ($warehouseId !== null) {
            WarehouseAccess::assert($actor, $warehouseId);

            return [$warehouseId];
        }

        return $actor->allowedWarehouseIds();
    }

    /**
     * @return Collection<int, User>
     */
    private function eligibleOperators(int $warehouseId): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->with(['role.permissions', 'warehouses'])
            ->orderBy('id')
            ->get()
            ->filter(static fn (User $user): bool => ! $user->isSuperAdmin()
                && $user->hasPermission('inbound.task.execute')
                && $user->canAccessWarehouse($warehouseId))
            ->values();
    }

    /**
     * @param  list<int>|null  $userIds
     * @return array<int, int>
     */
    private function activeWorkloads(?array $userIds = null, bool $lock = false): array
    {
        $query = InboundTask::query()
            ->whereNotNull('assigned_to')
            ->whereIn('status', InboundTaskStatus::activeValues());

        if ($userIds !== null) {
            $query->whereIn('assigned_to', $userIds);
        }

        if ($lock) {
            $query->orderBy('id')->lockForUpdate();
        }

        $workloads = [];

        foreach ($query->get(['assigned_to']) as $row) {
            $userId = (int) $row->assigned_to;
            $workloads[$userId] = ($workloads[$userId] ?? 0) + 1;
        }

        return $workloads;
    }

    private function assertEligibleOperator(User $operator, int $warehouseId): void
    {
        if (! $operator->is_active) {
            throw new BusinessRuleException('操作员已停用，不能接单');
        }

        if ($operator->isSuperAdmin()) {
            throw new BusinessRuleException('超级管理员不参与入库任务接单');
        }

        if (! $operator->canAccessWarehouse($warehouseId)) {
            throw new BusinessRuleException('操作员没有该仓库的接单授权');
        }

        if (! $operator->hasPermission('inbound.task.execute')) {
            throw new BusinessRuleException('操作员没有执行入库任务的权限');
        }
    }

    private function assertPermission(User $actor, string $permission, ?AgentExecutionGrant $grant = null): void
    {
        if (! $actor->hasPermission($permission) && ! ($grant !== null && $grant->permits($actor, $permission))) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }
}
