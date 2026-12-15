<?php

namespace Tests\Feature\Services;

use App\Enums\AgentAction;
use App\Enums\AgentCommandStatus;
use App\Exceptions\BusinessRuleException;
use App\Jobs\ExecuteAgentCommandJob;
use App\Models\AgentAuthorization;
use App\Models\AgentCommand;
use App\Models\AgentManualItem;
use App\Models\Document;
use App\Models\InboundTask;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundWave;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\TransferRoute;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AgentAuthorizationService;
use App\Services\AgentExecutionService;
use App\Services\DocumentService;
use App\Services\OutboundPickingExecutionService;
use App\Services\OutboundTaskService;
use App\Services\StockService;
use App\Services\TransferPlanPolicyService;
use App\Services\TransferPlanService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class AgentExecutionServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    private ?User $adminUser = null;

    public function test_aggregate_and_assign_commands_enforce_grants_thresholds_and_idempotency(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule([], $this->admin());
        $this->approvedInboundLine($warehouse, $item, $lot, $location, '6.000');
        $operator = $this->userWithPermissions(['inbound.task.execute'], [$warehouse->id]);
        $agent = $this->agentUser([$warehouse->id]);
        $grantAdmin = $this->grantAdmin();
        $service = app(AgentExecutionService::class);

        $noGrant = $service->submit($agent, [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-cmd-no-grant',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $noGrant->status);
        $this->assertSame('permission_denied', $noGrant->error_code);
        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertSame('open', AgentManualItem::query()->firstOrFail()->status);

        $this->grant($grantAdmin, $agent, $warehouse, 'aggregate_inbound_tasks', '5.999');
        $over = $service->submit($agent, [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-cmd-over-threshold',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $over->status);
        $this->assertSame('over_threshold', $over->error_code);
        $this->assertDatabaseCount('inbound_tasks', 0);

        $this->grant($grantAdmin, $agent, $warehouse, 'aggregate_inbound_tasks', '6.000');
        $payload = [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-cmd-aggregate-1',
        ];
        $first = $service->submit($agent, $payload);
        $command = $first['command'];

        $this->assertFalse($first['replayed']);
        $this->assertSame(AgentCommandStatus::Completed, $command->status);
        $this->assertSame('6.000', $command->quantity);
        $this->assertSame(1, $command->result['task_count']);
        $this->assertSame('6.000', $command->result['planned_quantity']);
        $this->assertSame(1, $command->attempts);
        $this->assertSame('6.000', $command->authorization_snapshot['quantities'][$warehouse->id]);
        $this->assertDatabaseCount('inbound_tasks', 1);
        $task = InboundTask::query()->firstOrFail();
        $this->assertSame($agent->id, $task->created_by);
        $this->assertSame($agent->id, $command->agent_id);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $agent->id,
            'action' => 'agent.command.complete',
            'target_type' => 'agent_command',
            'target_id' => $command->id,
        ]);

        $replayed = $service->submit($agent, $payload);
        $this->assertTrue($replayed['replayed']);
        $this->assertSame($command->id, $replayed['command']->id);
        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertSame(1, AgentCommand::query()->where('idempotency_key', 'agent-cmd-aggregate-1')->count());

        try {
            $service->submit($agent, [...$payload, 'payload' => ['rule_version_id' => 999]]);
            $this->fail('相同幂等键不同请求必须被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('幂等键', $exception->getMessage());
        }
        $this->assertDatabaseCount('inbound_tasks', 1);

        $noCandidates = $service->submit($agent, [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-cmd-aggregate-2',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $noCandidates->status);
        $this->assertSame('no_candidates', $noCandidates->error_code);
        $this->assertDatabaseCount('inbound_tasks', 1);

        $this->grant($grantAdmin, $agent, $warehouse, 'assign_inbound_task', '5.999');
        $assignOver = $service->submit($agent, [
            'action' => AgentAction::AssignInboundTask->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['task_id' => $task->id, 'user_id' => $operator->id],
            'idempotency_key' => 'agent-cmd-assign-over',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $assignOver->status);
        $this->assertSame('over_threshold', $assignOver->error_code);
        $this->assertNull($task->fresh()->assigned_to);

        $this->grant($grantAdmin, $agent, $warehouse, 'assign_inbound_task', '6.000');
        $assigned = $service->submit($agent, [
            'action' => AgentAction::AssignInboundTask->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['task_id' => $task->id, 'user_id' => $operator->id],
            'idempotency_key' => 'agent-cmd-assign-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $assigned->status);
        $this->assertSame($operator->id, $assigned->result['assigned_to']);
        $this->assertSame('assigned', $task->fresh()->status->value);
        $this->assertSame($operator->id, $task->fresh()->assigned_to);
    }

    public function test_outbound_wave_create_and_release_commands_and_revocation_before_queued_execution(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishOutboundWaveRule([], $this->admin());
        $linePayload = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $this->admin());
        $task = app(OutboundTaskService::class)->createFromDocumentLine($this->admin(), $linePayload['line']->id);
        $agent = $this->agentUser([$warehouse->id]);
        $grantAdmin = $this->grantAdmin();
        $grant = $this->grant($grantAdmin, $agent, $warehouse, 'create_outbound_wave', '5.000');
        $service = app(AgentExecutionService::class);
        Queue::fake([ExecuteAgentCommandJob::class]);

        $queued = $service->submit($agent, [
            'action' => AgentAction::CreateOutboundWave->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['picking_strategy' => 'by_order'],
            'idempotency_key' => 'agent-cmd-wave-revoked',
            'queue' => true,
        ]);

        $this->assertTrue($queued['queued']);
        $this->assertSame(AgentCommandStatus::Pending, $queued['command']->status);
        Queue::assertPushed(ExecuteAgentCommandJob::class, function (ExecuteAgentCommandJob $job) use ($queued): bool {
            return $job->commandId === $queued['command']->id
                && $job->tries === 3
                && $job->backoff === [10, 60];
        });

        app(AgentAuthorizationService::class)->revoke($grantAdmin, $grant->fresh());
        $job = new ExecuteAgentCommandJob($queued['command']->id);
        $job->handle(app(AgentExecutionService::class));
        $revoked = $queued['command']->fresh();
        $this->assertSame(AgentCommandStatus::Manual, $revoked->status);
        $this->assertSame('permission_denied', $revoked->error_code);
        $this->assertDatabaseCount('outbound_waves', 0);
        $this->assertSame('pending', $task->fresh()->status->value);

        $ledgerBefore = StockTransaction::query()->count();
        $this->grant($grantAdmin, $agent, $warehouse, 'create_outbound_wave', '5.000');
        $created = $service->submit($agent, [
            'action' => AgentAction::CreateOutboundWave->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['picking_strategy' => 'by_order'],
            'idempotency_key' => 'agent-cmd-wave-create-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $created->status);
        $waveId = $created->result['wave_id'];
        $wave = OutboundWave::query()->findOrFail($waveId);
        $this->assertSame('planned', $wave->status->value);
        $this->assertSame(1, $wave->task_count);
        $this->assertSame('5.000', $wave->planned_quantity);
        $this->assertSame('waved', $task->fresh()->status->value);
        $this->assertSame($ledgerBefore, StockTransaction::query()->count());

        $this->grant($grantAdmin, $agent, $warehouse, 'release_outbound_wave', '4.999');
        $releaseOver = $service->submit($agent, [
            'action' => AgentAction::ReleaseOutboundWave->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['wave_id' => $waveId],
            'idempotency_key' => 'agent-cmd-release-over',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $releaseOver->status);
        $this->assertSame('over_threshold', $releaseOver->error_code);
        $this->assertSame('planned', $wave->fresh()->status->value);

        $this->grant($grantAdmin, $agent, $warehouse, 'release_outbound_wave', '5.000');
        $released = $service->submit($agent, [
            'action' => AgentAction::ReleaseOutboundWave->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['wave_id' => $waveId],
            'idempotency_key' => 'agent-cmd-release-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $released->status);
        $this->assertSame('released', $released->result['status']);
        $this->assertSame('released', $wave->fresh()->status->value);
        $this->assertSame('released', $task->fresh()->status->value);
        $this->assertSame($ledgerBefore, StockTransaction::query()->count());
    }

    public function test_review_and_ship_commands_use_explicit_grants_and_existing_stock_service(): void
    {
        $setup = $this->releasedOutboundTask('5.000');
        $execution = app(OutboundPickingExecutionService::class);
        $task = $execution->claim($setup['picker'], $setup['task']);
        $task = $execution->recordPick($setup['picker'], $task, '5.000', 'agent-pick-1');
        $this->assertSame('pending_review', $task->status->value);
        $agent = $this->agentUser([$setup['warehouse']->id]);
        $grantAdmin = $this->grantAdmin();
        $service = app(AgentExecutionService::class);
        $ledgerBefore = StockTransaction::query()->where('document_id', $setup['document']->id)->count();
        $this->grant($grantAdmin, $agent, $setup['warehouse'], 'review_outbound_task', '5.000');
        $reviewed = $service->submit($agent, [
            'action' => AgentAction::ReviewOutboundTask->value,
            'warehouse_id' => $setup['warehouse']->id,
            'payload' => ['task_id' => $task->id],
            'idempotency_key' => 'agent-cmd-review-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $reviewed->status);
        $this->assertSame('reviewed', $task->fresh()->status->value);
        $this->assertSame($ledgerBefore, StockTransaction::query()->where('document_id', $setup['document']->id)->count());

        $this->grant($grantAdmin, $agent, $setup['warehouse'], 'ship_outbound_task', '4.999');
        $over = $service->submit($agent, [
            'action' => AgentAction::ShipOutboundTask->value,
            'warehouse_id' => $setup['warehouse']->id,
            'payload' => ['task_id' => $task->id],
            'idempotency_key' => 'agent-cmd-ship-over',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $over->status);
        $this->assertSame('over_threshold', $over->error_code);
        $this->assertSame('reviewed', $task->fresh()->status->value);
        $this->assertSame('draft', $setup['document']->fresh()->status->value);
        $this->assertSame($ledgerBefore, StockTransaction::query()->where('document_id', $setup['document']->id)->count());

        $this->grant($grantAdmin, $agent, $setup['warehouse'], 'ship_outbound_task', '5.000');
        $shipped = $service->submit($agent, [
            'action' => AgentAction::ShipOutboundTask->value,
            'warehouse_id' => $setup['warehouse']->id,
            'payload' => ['task_id' => $task->id],
            'idempotency_key' => 'agent-cmd-ship-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $shipped->status);
        $this->assertSame('completed', $task->fresh()->status->value);
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame($ledgerBefore + 1, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
        $this->assertSame('consumed', $setup['reservation']->fresh()->status);
        $balance = StockBalance::query()
            ->where('warehouse_id', $setup['warehouse']->id)
            ->where('item_id', $setup['item']->id)
            ->where('lot_id', $setup['lot']->id)
            ->first();
        $this->assertSame('0.000', $balance === null ? '0.000' : (string) $balance->quantity);
        $this->assertSame(1, AgentCommand::query()->where('action', 'ship_outbound_task')->where('error_code', 'over_threshold')->count());
    }

    public function test_approve_document_and_create_transfer_commands_go_through_existing_services_without_shortcut_stock_writes(): void
    {
        $grantAdmin = $this->grantAdmin();
        $service = app(AgentExecutionService::class);
        $documents = app(DocumentService::class);

        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $inbound = $documents->create($this->admin(), [
            'doc_type' => 'inbound',
            'biz_type' => 'purchase_inbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_no' => 'AGENT-LOT',
                'location_id' => $location->id,
                'quantity' => '6.000',
            ]],
        ]);
        $agent = $this->agentUser([$warehouse->id]);
        $this->grant($grantAdmin, $agent, $warehouse, 'approve_document', '6.000');
        $approved = $service->submit($agent, [
            'action' => AgentAction::ApproveDocument->value,
            'warehouse_id' => $warehouse->id,
            'payload' => ['document_id' => $inbound->id],
            'idempotency_key' => 'agent-cmd-approve-inbound-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $approved->status);
        $this->assertSame('approved', $inbound->fresh()->status->value);
        $this->assertSame(1, StockTransaction::query()->where('document_id', $inbound->id)->count());
        $this->assertSame('6.000', (string) StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->value('quantity'));

        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $this->assertNotNull($targetLocation);
        $transferItem = Item::factory()->create();
        $transferLot = Lot::factory()->for($transferItem)->create();
        $stock = app(StockService::class);
        $stock->change($source->id, $sourceLocation->id, $transferItem->id, $transferLot->id, '10.000');
        TransferRoute::factory()->create([
            'source_warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'cost_per_unit' => '1.000',
            'distance_km' => '10.000',
        ]);
        $policy = app(TransferPlanPolicyService::class)->publish($this->admin(), [
            'cost_weight' => '1.000',
            'distance_weight' => '0.000',
            'max_sources_per_item' => null,
        ]);
        $planner = $this->userWithPermissions(
            ['stock.transfer.plan.view', 'stock.transfer.plan.create'],
            [$target->id, $source->id],
        );
        $plan = app(TransferPlanService::class)->create($planner, [
            'policy_version_id' => $policy->id,
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $transferItem->id,
                'quantity' => '8.000',
            ]],
            'idempotency_key' => 'agent-plan-source-1',
        ]);
        $transferAgent = $this->agentUser([$target->id, $source->id]);
        $this->grant($grantAdmin, $transferAgent, $target, 'create_transfer', '8.000');
        $this->grant($grantAdmin, $transferAgent, $source, 'create_transfer', '7.999');
        $over = $service->submit($transferAgent, [
            'action' => AgentAction::CreateTransfer->value,
            'warehouse_id' => $target->id,
            'payload' => ['plan_id' => $plan->id],
            'idempotency_key' => 'agent-cmd-transfer-over',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $over->status);
        $this->assertSame('over_threshold', $over->error_code);
        $this->assertSame('planned', $plan->fresh()->status->value);
        $this->assertDatabaseCount('transfer_plan_documents', 0);

        $ledgerBefore = StockTransaction::query()->count();
        $this->grant($grantAdmin, $transferAgent, $source, 'create_transfer', '8.000');
        $confirmed = $service->submit($transferAgent, [
            'action' => AgentAction::CreateTransfer->value,
            'warehouse_id' => $target->id,
            'payload' => ['plan_id' => $plan->id],
            'idempotency_key' => 'agent-cmd-transfer-1',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Completed, $confirmed->status);
        $this->assertSame('confirmed', $plan->fresh()->status->value);
        $this->assertSame($ledgerBefore, StockTransaction::query()->count());
        $this->assertDatabaseCount('transfer_plan_documents', 1);
        $this->assertSame('draft', Document::query()->where('doc_type', 'transfer')->sole()->status->value);
    }

    public function test_agent_identity_boundaries_and_revocation_blocked_before_execution(): void
    {
        $warehouse = Warehouse::factory()->create();
        $other = Warehouse::factory()->create();
        $agent = $this->agentUser([$warehouse->id]);
        $otherAgent = $this->agentUser([$warehouse->id]);
        $service = app(AgentExecutionService::class);

        try {
            $service->submit($agent, [
                'agent_id' => $otherAgent->id,
                'action' => AgentAction::AggregateInboundTasks->value,
                'warehouse_id' => $warehouse->id,
                'idempotency_key' => 'agent-cmd-cross-agent',
            ]);
            $this->fail('Agent 不能使用其他 Agent 身份');
        } catch (AuthorizationException $exception) {
            $this->assertStringContainsString('只能以自己的身份', $exception->getMessage());
        }

        $humanWithoutRun = $this->userWithPermissions([], [$warehouse->id]);

        try {
            $service->submit($humanWithoutRun, [
                'agent_id' => $agent->id,
                'action' => AgentAction::AggregateInboundTasks->value,
                'warehouse_id' => $warehouse->id,
                'idempotency_key' => 'agent-cmd-human-denied',
            ]);
            $this->fail('普通用户缺少触发权限应被拒绝');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('agent_commands', 0);
        }

        $nonAgent = User::factory()->create();

        try {
            $service->submit($agent, [
                'agent_id' => $nonAgent->id,
                'action' => AgentAction::AggregateInboundTasks->value,
                'warehouse_id' => $warehouse->id,
                'idempotency_key' => 'agent-cmd-non-agent',
            ]);
            $this->fail('非 Agent 身份不能作为执行主体');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('agent_commands', 0);
        }

        $humanTrigger = $this->userWithPermissions(['agent.execution.run'], [$warehouse->id]);
        $triggered = $service->submit($humanTrigger, [
            'agent_id' => $agent->id,
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-cmd-human-trigger',
        ])['command'];
        $this->assertSame(AgentCommandStatus::Manual, $triggered->status);
        $this->assertSame('permission_denied', $triggered->error_code);
        $this->assertSame($humanTrigger->id, $triggered->triggered_by);
        $this->assertSame($agent->id, $triggered->agent_id);
        $this->assertDatabaseCount('agent_manual_items', 1);
    }

    /**
     * @param  list<int>  $warehouseIds
     */
    private function agentUser(array $warehouseIds): User
    {
        $user = $this->userWithPermissions([], $warehouseIds);
        $user->update(['is_agent' => true]);

        return $user->refresh();
    }

    private function grantAdmin(): User
    {
        return $this->userWithPermissions(['system.agent.authorization.manage']);
    }

    private function grant(
        User $admin,
        User $agent,
        Warehouse $warehouse,
        string $action,
        ?string $maxQuantity = '10.000',
    ): AgentAuthorization {
        return app(AgentAuthorizationService::class)->grant($admin, [
            'user_id' => $agent->id,
            'warehouse_id' => $warehouse->id,
            'action' => $action,
            'max_quantity' => $maxQuantity,
        ]);
    }

    private function admin(): User
    {
        return $this->adminUser ??= $this->superAdmin();
    }
}
