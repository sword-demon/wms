<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\AgentCommandStatus;
use App\Enums\DocumentStatus;
use App\Enums\OutboundTaskStatus;
use App\Exceptions\AgentCommandException;
use App\Exceptions\BusinessRuleException;
use App\Jobs\ExecuteAgentCommandJob;
use App\Models\AgentAuthorization;
use App\Models\AgentCommand;
use App\Models\Document;
use App\Models\InboundTask;
use App\Models\OutboundTask;
use App\Models\OutboundWave;
use App\Models\TransferPlan;
use App\Models\User;
use App\Support\AgentExecutionGrant;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Agent 授权执行：提交命令、逐动作预检并显式校验仓库/动作/数量阈值，
 * 通过受控授权凭证调用既有业务服务；失败与队列耗尽进入人工处理列表。
 */
class AgentExecutionService
{
    public function __construct(
        private readonly AgentAuthorizationService $authorizations,
        private readonly AgentManualService $manual,
        private readonly InboundTaskService $inbound,
        private readonly OutboundWaveService $waves,
        private readonly OutboundPickingExecutionService $picking,
        private readonly TransferPlanService $transfers,
        private readonly DocumentService $documents,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{command: AgentCommand, replayed: bool, queued: bool}
     */
    public function submit(User $actor, array $data): array
    {
        $action = AgentAction::tryFrom((string) ($data['action'] ?? ''));

        if ($action === null) {
            throw new BusinessRuleException('不支持的 Agent 授权动作');
        }

        $warehouseId = (int) ($data['warehouse_id'] ?? 0);

        if ($warehouseId <= 0) {
            throw new BusinessRuleException('必须指定仓库');
        }

        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));

        if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
            throw new BusinessRuleException('Agent 命令必须提供 1~100 字的幂等键');
        }

        $queue = (bool) ($data['queue'] ?? false);
        $agentId = isset($data['agent_id'])
            ? (int) $data['agent_id']
            : ($actor->is_agent ? (int) $actor->getKey() : 0);
        $agent = User::query()->find($agentId);

        if (! $agent instanceof User || ! $agent->is_agent || ! $agent->is_active) {
            throw new AuthorizationException('指定的 Agent 身份无效或未启用');
        }

        if ($actor->is_agent) {
            if ($actor->getKey() !== $agent->getKey()) {
                throw new AuthorizationException('Agent 只能以自己的身份提交执行命令');
            }
        } else {
            if (! $actor->hasPermission('agent.execution.run')) {
                throw new AuthorizationException('没有权限触发 Agent 授权执行');
            }

            WarehouseAccess::assert($actor, $warehouseId);
        }

        $payload = $this->sanitizePayload($payload);
        $requestHash = hash('sha256', json_encode([
            'agent_id' => $agent->getKey(),
            'triggered_by' => $actor->getKey(),
            'action' => $action->value,
            'warehouse_id' => $warehouseId,
            'payload' => $payload,
        ], JSON_THROW_ON_ERROR));
        $existing = AgentCommand::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            $this->assertSameRequest($existing, $requestHash);

            return ['command' => $existing, 'replayed' => true, 'queued' => false];
        }

        $maxAttempts = max(1, (int) config('agent.execution.queue.tries', 3));

        try {
            $command = DB::transaction(function () use (
                $actor,
                $agent,
                $action,
                $warehouseId,
                $payload,
                $idempotencyKey,
                $requestHash,
                $maxAttempts,
            ): AgentCommand {
                return AgentCommand::query()->create([
                    'agent_id' => $agent->getKey(),
                    'triggered_by' => $actor->getKey(),
                    'action' => $action,
                    'warehouse_id' => $warehouseId,
                    'payload' => $payload,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'status' => AgentCommandStatus::Pending,
                    'attempts' => 0,
                    'max_attempts' => $maxAttempts,
                ]);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = AgentCommand::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertSameRequest($existing, $requestHash);

            return ['command' => $existing, 'replayed' => true, 'queued' => false];
        }

        $this->audit->record($actor, 'agent.command.create', $command, [
            'agent_id' => $agent->getKey(),
            'action' => $action->value,
            'warehouse_id' => $warehouseId,
            'idempotency_key' => $idempotencyKey,
            'queue' => $queue,
        ]);

        if ($queue) {
            ExecuteAgentCommandJob::dispatch($command->getKey());
            $command = $command->refresh();

            return ['command' => $command, 'replayed' => false, 'queued' => true];
        }

        try {
            $command = $this->execute($command);
        } catch (Throwable $exception) {
            $command = $this->markManualFailure($command, 'transient_error', $exception->getMessage());
        }

        return ['command' => $command, 'replayed' => false, 'queued' => false];
    }

    public function execute(AgentCommand $command): AgentCommand
    {
        $fresh = AgentCommand::query()->find($command->getKey());

        if (! $fresh instanceof AgentCommand) {
            throw new BusinessRuleException('Agent 命令不存在');
        }

        if ($fresh->status->isTerminal()) {
            return $fresh;
        }

        $fresh->update([
            'status' => AgentCommandStatus::Processing,
            'attempts' => $fresh->attempts + 1,
            'started_at' => $fresh->started_at ?? now(),
            'last_attempt_at' => now(),
            'error_code' => null,
            'error_message' => null,
        ]);
        $fresh->refresh();
        $agent = User::query()->find($fresh->agent_id);

        if (! $agent instanceof User || ! $agent->is_agent || ! $agent->is_active) {
            return $this->markManualFailure($fresh, 'permission_denied', 'Agent 身份不存在、非 Agent 或已停用');
        }

        try {
            /** @var array{grant: AgentExecutionGrant, run: Closure, quantities: array<int, string>, primary_quantity: string, snapshot: array<string, mixed>} $plan */
            $plan = $this->preflight($fresh, $agent);
        } catch (AuthorizationException $exception) {
            return $this->markManualFromAuthorization($fresh, $exception);
        } catch (AgentCommandException $exception) {
            return $this->markManualFailure($fresh, $exception->errorCode, $exception->getMessage());
        } catch (BusinessRuleException $exception) {
            return $this->markManualFailure($fresh, 'business_conflict', $exception->getMessage());
        }

        $fresh->update([
            'quantity' => $plan['primary_quantity'],
            'authorization_snapshot' => $plan['snapshot'],
        ]);
        $fresh->refresh();

        try {
            $result = DB::transaction(function () use ($fresh, $agent, $plan): array {
                /** @var array{result: array<string, mixed>, quantities: array<int, string>} $outcome */
                $outcome = ($plan['run'])($fresh, $agent, $plan['grant']);
                $this->assertAuthorizedForQuantities($agent, $fresh, $outcome['quantities']);
                $fresh->update([
                    'status' => AgentCommandStatus::Completed,
                    'result' => $outcome['result'],
                    'quantity' => $outcome['quantities'][$fresh->warehouse_id] ?? $plan['primary_quantity'],
                    'authorization_snapshot' => array_merge($plan['snapshot'], [
                        'checked_quantities' => $outcome['quantities'],
                    ]),
                    'error_code' => null,
                    'error_message' => null,
                    'finished_at' => now(),
                ]);

                return $outcome['result'];
            }, attempts: 3);
        } catch (AuthorizationException $exception) {
            return $this->markManualFromAuthorization($fresh, $exception);
        } catch (AgentCommandException $exception) {
            return $this->markManualFailure($fresh, $exception->errorCode, $exception->getMessage());
        } catch (BusinessRuleException $exception) {
            return $this->markManualFailure($fresh, 'business_conflict', $exception->getMessage());
        }

        $completedCommandId = $fresh->getKey();
        $fresh = AgentCommand::query()->whereKey($completedCommandId)->first();
        $fresh = $fresh instanceof AgentCommand ? $fresh : $command;
        $this->audit->record($agent, 'agent.command.complete', $fresh, [
            'agent_id' => $agent->getKey(),
            'action' => $fresh->action->value,
            'warehouse_id' => $fresh->warehouse_id,
            'quantity' => $fresh->quantity,
            'result' => $result,
        ]);

        return $fresh;
    }

    public function markExhausted(int $commandId, ?Throwable $exception, int $attempts): ?AgentCommand
    {
        $command = AgentCommand::query()->find($commandId);

        if (! $command instanceof AgentCommand || $command->status === AgentCommandStatus::Completed) {
            return $command;
        }

        if ($command->status === AgentCommandStatus::Manual) {
            return $command;
        }

        $message = $exception?->getMessage();
        $message = is_string($message) && $message !== '' ? $message : 'Agent 命令队列重试耗尽';

        return $this->markManualFailure($command, 'queue_exhausted', $message, max(1, $attempts));
    }

    /**
     * @return array<string, mixed>
     */
    private function preflight(AgentCommand $command, User $agent): array
    {
        $warehouseId = $command->warehouse_id;
        WarehouseAccess::assert($agent, $warehouseId);
        $this->authorizations->assertAuthorized($agent, $warehouseId, $command->action->value, '0.000');
        $payload = $command->payload;
        $action = $command->action;

        return match ($action) {
            AgentAction::AggregateInboundTasks => $this->preflightAggregate($command, $agent, $warehouseId, $payload),
            AgentAction::AssignInboundTask => $this->preflightAssign($command, $agent, $warehouseId, $payload),
            AgentAction::CreateOutboundWave => $this->preflightCreateWave($command, $agent, $warehouseId, $payload),
            AgentAction::ReleaseOutboundWave => $this->preflightReleaseWave($command, $agent, $warehouseId, $payload),
            AgentAction::ReviewOutboundTask => $this->preflightReviewTask($command, $agent, $warehouseId, $payload),
            AgentAction::ShipOutboundTask => $this->preflightShipTask($command, $agent, $warehouseId, $payload),
            AgentAction::CreateTransfer => $this->preflightTransfer($command, $agent, $warehouseId, $payload),
            AgentAction::ApproveDocument => $this->preflightApproveDocument($command, $agent, $warehouseId, $payload),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightAggregate(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $ruleVersionId = $this->optionalInt($payload, 'rule_version_id', '入库规则版本无效');
        $previewGrant = new AgentExecutionGrant($agent->getKey(), $command->action, [$warehouseId], '0.000');
        $suggestion = $this->inbound->suggest($agent, $warehouseId, $ruleVersionId, $previewGrant);
        $total = '0.000';

        foreach ($suggestion['proposed_tasks'] as $task) {
            $total = Quantity::add($total, Quantity::normalize((string) $task['planned_quantity']));
        }

        if (! Quantity::isPositive($total)) {
            throw new AgentCommandException('no_candidates', '没有符合条件的入库任务候选');
        }

        return $this->buildPlan($command, $agent, [$warehouseId => $total], function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($warehouseId, $ruleVersionId): array {
            $result = $this->inbound->aggregate(
                $actor,
                $warehouseId,
                $ruleVersionId,
                'agent-command-'.$lockedCommand->getKey(),
                $grant,
            );
            $actual = '0.000';

            foreach ($result['tasks'] as $task) {
                $actual = Quantity::add($actual, (string) $task->planned_quantity);
            }

            if (! Quantity::isPositive($actual) && ! $result['replayed']) {
                throw new AgentCommandException('no_candidates', '未生成任何入库任务');
            }

            return [
                'result' => [
                    'task_ids' => $result['tasks']->map(static fn (InboundTask $task): int => (int) $task->getKey())->all(),
                    'task_count' => $result['tasks']->count(),
                    'planned_quantity' => $actual,
                    'eligible_lines' => $result['eligible_lines'],
                    'skipped_lines' => $result['skipped_lines'],
                    'replayed' => $result['replayed'],
                    'rule_version_id' => $result['rule_version']->getKey(),
                ],
                'quantities' => [$warehouseId => $actual],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightAssign(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $taskId = $this->requiredInt($payload, 'task_id', '入库任务 ID');
        $userId = $this->optionalInt($payload, 'user_id', '操作员 ID 无效');
        $task = InboundTask::query()->find($taskId);

        if (! $task instanceof InboundTask) {
            throw new AgentCommandException('invalid_payload', '入库任务不存在');
        }

        if ($task->warehouse_id !== $warehouseId) {
            throw new AgentCommandException('warehouse_mismatch', '入库任务不属于命令仓库');
        }

        if (! $task->status->isActive()) {
            throw new AgentCommandException('state_conflict', '入库任务已结束，不能分配');
        }

        $quantity = Quantity::normalize((string) $task->planned_quantity);

        return $this->buildPlan($command, $agent, [$warehouseId => $quantity], function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($task, $userId, $warehouseId): array {
            $assigned = $this->inbound->assign($actor, $task, $userId, $grant);

            return [
                'result' => [
                    'task_id' => $assigned->getKey(),
                    'task_no' => $assigned->task_no,
                    'status' => $assigned->status->value,
                    'assigned_to' => $assigned->assigned_to,
                    'planned_quantity' => (string) $assigned->planned_quantity,
                ],
                'quantities' => [$warehouseId => (string) $assigned->planned_quantity],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightCreateWave(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $ruleVersionId = $this->optionalInt($payload, 'rule_version_id', '波次规则版本无效');
        $pickingStrategy = $this->stringOrNull($payload, 'picking_strategy', '拣货策略无效');
        $remark = $this->stringOrNull($payload, 'remark', '备注无效', 500);
        $previewGrant = new AgentExecutionGrant($agent->getKey(), $command->action, [$warehouseId], '0.000');
        $preview = $this->waves->preview($agent, $warehouseId, $ruleVersionId, $previewGrant);
        $total = '0.000';

        foreach ($preview['selected'] as $task) {
            $total = Quantity::add($total, (string) $task->planned_quantity);
        }

        if ($preview['selected']->isEmpty() || ! Quantity::isPositive($total)) {
            throw new AgentCommandException('no_candidates', '没有符合条件的待执行出库任务');
        }

        return $this->buildPlan($command, $agent, [$warehouseId => $total], function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($warehouseId, $ruleVersionId, $pickingStrategy, $remark): array {
            $wave = $this->waves->create($actor, [
                'warehouse_id' => $warehouseId,
                'rule_version_id' => $ruleVersionId,
                'picking_strategy' => $pickingStrategy,
                'remark' => $remark,
                'idempotency_key' => 'agent-command-'.$lockedCommand->getKey(),
            ], $grant);

            return [
                'result' => [
                    'wave_id' => $wave->getKey(),
                    'wave_no' => $wave->wave_no,
                    'status' => $wave->status->value,
                    'task_count' => $wave->task_count,
                    'planned_quantity' => (string) $wave->planned_quantity,
                    'picking_strategy' => $wave->picking_strategy->value,
                ],
                'quantities' => [$warehouseId => (string) $wave->planned_quantity],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightReleaseWave(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $waveId = $this->requiredInt($payload, 'wave_id', '波次 ID');
        $wave = OutboundWave::query()->find($waveId);

        if (! $wave instanceof OutboundWave) {
            throw new AgentCommandException('invalid_payload', '波次不存在');
        }

        if ($wave->warehouse_id !== $warehouseId) {
            throw new AgentCommandException('warehouse_mismatch', '波次不属于命令仓库');
        }

        $quantity = Quantity::normalize((string) $wave->planned_quantity);

        return $this->buildPlan($command, $agent, [$warehouseId => $quantity], function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($wave, $warehouseId): array {
            $released = $this->waves->release($actor, $wave, $grant);

            return [
                'result' => [
                    'wave_id' => $released->getKey(),
                    'wave_no' => $released->wave_no,
                    'status' => $released->status->value,
                    'task_count' => $released->task_count,
                    'planned_quantity' => (string) $released->planned_quantity,
                    'released_at' => $released->released_at?->toIso8601String(),
                ],
                'quantities' => [$warehouseId => (string) $released->planned_quantity],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightReviewTask(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $task = $this->findOutboundTask($payload, $warehouseId);

        if (! in_array($task->status, [
            OutboundTaskStatus::PendingReview,
            OutboundTaskStatus::Reviewed,
            OutboundTaskStatus::Completed,
        ], true)) {
            throw new AgentCommandException('state_conflict', '出库任务当前状态不能复核');
        }

        $quantity = Quantity::normalize((string) $task->planned_quantity);

        return $this->buildPlan($command, $agent, [$warehouseId => $quantity], function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($task, $warehouseId): array {
            $reviewed = $this->picking->review($actor, $task, $grant);

            return [
                'result' => [
                    'task_id' => $reviewed->getKey(),
                    'task_no' => $reviewed->task_no,
                    'status' => $reviewed->status->value,
                    'planned_quantity' => (string) $reviewed->planned_quantity,
                    'picked_quantity' => (string) $reviewed->picked_quantity,
                ],
                'quantities' => [$warehouseId => (string) $reviewed->planned_quantity],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightShipTask(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $task = $this->findOutboundTask($payload, $warehouseId);

        if (! in_array($task->status, [
            OutboundTaskStatus::Reviewed,
            OutboundTaskStatus::Exception,
            OutboundTaskStatus::Completed,
        ], true)) {
            throw new AgentCommandException('state_conflict', '出库任务当前状态不能发货');
        }

        $quantity = Quantity::isPositive((string) $task->picked_quantity)
            ? Quantity::normalize((string) $task->picked_quantity)
            : Quantity::normalize((string) $task->planned_quantity);

        return $this->buildPlan($command, $agent, [$warehouseId => $quantity], function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($task, $warehouseId, $quantity): array {
            $shipped = $this->picking->ship($actor, $task, $grant);
            $document = Document::query()->find($shipped->document_id);

            return [
                'result' => [
                    'task_id' => $shipped->getKey(),
                    'task_no' => $shipped->task_no,
                    'status' => $shipped->status->value,
                    'document_id' => $shipped->document_id,
                    'document_status' => $document?->status->value,
                    'quantity' => (string) $shipped->picked_quantity,
                ],
                'quantities' => [$warehouseId => $quantity],
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightTransfer(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $planId = $this->optionalInt($payload, 'plan_id', '调拨计划 ID')
            ?? $this->optionalInt($payload, 'transfer_plan_id', '调拨计划 ID');

        if ($planId === null) {
            throw new AgentCommandException('invalid_payload', '缺少调拨计划 ID');
        }

        $plan = TransferPlan::query()->find($planId);

        if (! $plan instanceof TransferPlan) {
            throw new AgentCommandException('invalid_payload', '调拨计划不存在');
        }

        $quantities = [];
        $demands = $plan->result['demands'] ?? [];

        if (is_array($demands)) {
            foreach ($demands as $demand) {
                if (! is_array($demand)) {
                    continue;
                }

                $targetId = (int) ($demand['target_warehouse_id'] ?? 0);
                $allocations = is_array($demand['allocations'] ?? null) ? $demand['allocations'] : [];

                foreach ($allocations as $allocation) {
                    if (! is_array($allocation)) {
                        continue;
                    }

                    $sourceId = (int) ($allocation['source_warehouse_id'] ?? 0);
                    $quantity = Quantity::normalize((string) ($allocation['quantity'] ?? '0'));

                    if ($sourceId <= 0 || $targetId <= 0 || ! Quantity::isPositive($quantity)) {
                        continue;
                    }

                    $quantities[$sourceId] = Quantity::add($quantities[$sourceId] ?? '0.000', $quantity);
                    $quantities[$targetId] = Quantity::add($quantities[$targetId] ?? '0.000', $quantity);
                }
            }
        }

        if ($quantities === []) {
            throw new AgentCommandException('no_candidates', '调拨计划没有可执行的调拨明细');
        }

        if (! isset($quantities[$warehouseId])) {
            throw new AgentCommandException('warehouse_mismatch', '调拨计划不涉及命令仓库');
        }

        return $this->buildPlan($command, $agent, $quantities, function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($plan, $quantities): array {
            $confirmed = $this->transfers->confirm($actor, $plan);
            $documentIds = $confirmed->documents()->pluck('documents.id')->all();

            return [
                'result' => [
                    'plan_id' => $confirmed->getKey(),
                    'plan_no' => $confirmed->plan_no,
                    'status' => $confirmed->status->value,
                    'document_ids' => array_map('intval', $documentIds),
                    'document_count' => count($documentIds),
                ],
                'quantities' => $quantities,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function preflightApproveDocument(AgentCommand $command, User $agent, int $warehouseId, array $payload): array
    {
        $documentId = $this->requiredInt($payload, 'document_id', '单据 ID');
        $document = Document::query()->with('lines')->find($documentId);

        if (! $document instanceof Document) {
            throw new AgentCommandException('invalid_payload', '单据不存在');
        }

        $warehouses = [$document->warehouse_id];

        if ($document->target_warehouse_id !== null) {
            $warehouses[] = $document->target_warehouse_id;
        }

        $warehouses = array_values(array_unique(array_map('intval', $warehouses)));

        if (! in_array($warehouseId, $warehouses, true)) {
            throw new AgentCommandException('warehouse_mismatch', '单据不涉及命令仓库');
        }

        if ($document->status !== DocumentStatus::Draft) {
            throw new AgentCommandException('state_conflict', '单据不是草稿状态');
        }

        $quantity = '0.000';

        foreach ($document->lines as $line) {
            $quantity = Quantity::add($quantity, Quantity::normalize((string) $line->quantity));
        }

        if (! Quantity::isPositive($quantity)) {
            throw new AgentCommandException('state_conflict', '单据没有可审核数量');
        }

        $quantities = [];

        foreach ($warehouses as $involvedWarehouseId) {
            $quantities[$involvedWarehouseId] = $quantity;
        }

        return $this->buildPlan($command, $agent, $quantities, function (
            AgentCommand $lockedCommand,
            User $actor,
            AgentExecutionGrant $grant,
        ) use ($document, $warehouseId, $quantities): array {
            $approved = $this->documents->approve($actor, $document);

            return [
                'result' => [
                    'document_id' => $approved->getKey(),
                    'doc_no' => $approved->doc_no,
                    'doc_type' => $approved->doc_type->value,
                    'status' => $approved->status->value,
                    'quantity' => $quantities[$warehouseId] ?? '0.000',
                ],
                'quantities' => $quantities,
            ];
        });
    }

    /**
     * @param  array<int, string>  $quantities
     * @param  Closure(AgentCommand, User, AgentExecutionGrant): array{result: array<string, mixed>, quantities: array<int, string>}  $run
     * @return array<string, mixed>
     */
    private function buildPlan(AgentCommand $command, User $agent, array $quantities, Closure $run): array
    {
        $quantities = array_map(static fn (mixed $quantity): string => Quantity::normalize((string) $quantity), $quantities);
        ksort($quantities);
        $this->assertAuthorizedForQuantities($agent, $command, $quantities);
        $primaryQuantity = $quantities[$command->warehouse_id] ?? (string) reset($quantities);
        $authorizations = AgentAuthorization::query()
            ->where('user_id', $agent->getKey())
            ->where('action', $command->action->value)
            ->where('is_active', true)
            ->whereIn('warehouse_id', array_keys($quantities))
            ->get()
            ->keyBy('warehouse_id');
        $snapshot = [
            'checked_at' => now()->toIso8601String(),
            'action' => $command->action->value,
            'quantities' => $quantities,
            'warehouses' => array_map(static fn (int $id): array => [
                'warehouse_id' => $id,
                'max_quantity' => $authorizations->get($id)?->max_quantity,
            ], array_keys($quantities)),
        ];
        $grant = new AgentExecutionGrant(
            (int) $agent->getKey(),
            $command->action,
            array_map('intval', array_keys($quantities)),
            $primaryQuantity,
        );

        return [
            'grant' => $grant,
            'run' => $run,
            'quantities' => $quantities,
            'primary_quantity' => $primaryQuantity,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * @param  array<int, string>  $quantities
     */
    private function assertAuthorizedForQuantities(User $agent, AgentCommand $command, array $quantities): void
    {
        foreach ($quantities as $warehouseId => $quantity) {
            $warehouseId = (int) $warehouseId;
            WarehouseAccess::assert($agent, $warehouseId);
            $this->authorizations->assertAuthorized(
                $agent,
                $warehouseId,
                $command->action->value,
                Quantity::normalize((string) $quantity),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function findOutboundTask(array $payload, int $warehouseId): OutboundTask
    {
        $taskId = $this->requiredInt($payload, 'task_id', '出库任务 ID');
        $task = OutboundTask::query()->find($taskId);

        if (! $task instanceof OutboundTask) {
            throw new AgentCommandException('invalid_payload', '出库任务不存在');
        }

        if ($task->warehouse_id !== $warehouseId) {
            throw new AgentCommandException('warehouse_mismatch', '出库任务不属于命令仓库');
        }

        return $task;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function requiredInt(array $payload, string $key, string $label): int
    {
        $value = $this->optionalInt($payload, $key, $label.' 无效');

        if ($value === null) {
            throw new AgentCommandException('invalid_payload', '缺少'.$label);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function optionalInt(array $payload, string $key, string $message): ?int
    {
        $raw = $payload[$key] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_int($raw) && ! (is_string($raw) && ctype_digit($raw))) {
            throw new AgentCommandException('invalid_payload', $message);
        }

        $value = (int) $raw;

        if ($value < 1) {
            throw new AgentCommandException('invalid_payload', $message);
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stringOrNull(array $payload, string $key, string $message, int $maxLength = 100): ?string
    {
        $raw = $payload[$key] ?? null;

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || mb_strlen($raw) > $maxLength) {
            throw new AgentCommandException('invalid_payload', $message);
        }

        return $raw;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizePayload(array $payload): array
    {
        $sanitized = [];

        foreach ($payload as $key => $value) {
            if (preg_match('/password|secret|token|authorization|api[_-]?key/i', (string) $key) === 1) {
                continue;
            }

            $sanitized[$key] = is_array($value) ? $this->sanitizePayload($value) : $value;
        }

        return $sanitized;
    }

    private function assertSameRequest(AgentCommand $existing, string $requestHash): void
    {
        if ($existing->request_hash !== $requestHash) {
            throw new BusinessRuleException('幂等键已用于不同的 Agent 执行命令');
        }
    }

    private function markManualFromAuthorization(AgentCommand $command, AuthorizationException $exception): AgentCommand
    {
        $message = $exception->getMessage();
        $errorCode = str_contains($message, '阈值') ? 'over_threshold' : 'permission_denied';

        return $this->markManualFailure($command, $errorCode, $message);
    }

    private function markManualFailure(
        AgentCommand $command,
        string $errorCode,
        string $message,
        ?int $attempts = null,
    ): AgentCommand {
        $fresh = AgentCommand::query()->find($command->getKey());

        if (! $fresh instanceof AgentCommand) {
            return $command;
        }

        if ($fresh->status === AgentCommandStatus::Completed) {
            return $fresh;
        }

        $sanitized = $this->sanitizeErrorMessage($message);
        $attempts = max(1, $attempts ?? $fresh->attempts, $fresh->attempts);
        $fresh->update([
            'status' => AgentCommandStatus::Manual,
            'error_code' => $errorCode,
            'error_message' => $sanitized,
            'attempts' => $attempts,
            'finished_at' => $fresh->finished_at ?? now(),
        ]);
        $fresh->refresh();
        $this->manual->record($fresh, $errorCode, $sanitized, $attempts);
        $agent = User::query()->find($fresh->agent_id);
        $this->audit->record($agent, 'agent.command.fail', $fresh, [
            'agent_id' => $fresh->agent_id,
            'action' => $fresh->action->value,
            'warehouse_id' => $fresh->warehouse_id,
            'error_code' => $errorCode,
            'error_message' => $sanitized,
            'attempts' => $attempts,
        ]);

        return $fresh;
    }

    private function sanitizeErrorMessage(string $message): string
    {
        $message = preg_replace('/\bsk-[A-Za-z0-9_\-]+\b/', '***', $message) ?? $message;
        $message = preg_replace('/Bearer\s+\S+/i', 'Bearer ***', $message) ?? $message;

        return mb_substr(trim($message), 0, 800);
    }
}
