<?php

namespace Tests\Feature\Api\V1;

use App\Enums\AgentAction;
use App\Jobs\ExecuteAgentCommandJob;
use App\Models\AgentCommand;
use App\Models\AgentManualItem;
use App\Models\AuditLog;
use App\Models\InboundTask;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AgentAuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class AgentExecutionApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_agent_submits_authorized_command_replays_filters_and_is_audited(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule([], $this->admin());
        $this->approvedInboundLine($warehouse, $item, $lot, $location, '6.000');
        $agent = $this->agentUser([$warehouse->id]);
        $grantAdmin = $this->userWithPermissions(
            ['system.agent.authorization.view', 'system.agent.authorization.manage'],
            [$warehouse->id],
        );
        Sanctum::actingAs($grantAdmin);
        $this->postJson('/api/v1/agent-authorizations', [
            'user_id' => $agent->id,
            'warehouse_id' => $warehouse->id,
            'action' => AgentAction::AggregateInboundTasks->value,
            'max_quantity' => '6.000',
        ])->assertCreated()
            ->assertJsonPath('data.authorization.action', 'aggregate_inbound_tasks')
            ->assertJsonPath('data.authorization.max_quantity', '6.000');

        Sanctum::actingAs($agent);
        $payload = [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-agent-command-aggregate-1',
            'payload' => [],
        ];
        $created = $this->postJson('/api/v1/agent-commands', $payload)
            ->assertCreated()
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.queued', false)
            ->assertJsonPath('data.command.status', 'completed')
            ->assertJsonPath('data.command.agent_id', $agent->id)
            ->assertJsonPath('data.command.action', 'aggregate_inbound_tasks')
            ->assertJsonPath('data.command.result.task_count', 1)
            ->assertJsonPath('data.command.result.planned_quantity', '6.000')
            ->assertJsonPath('data.command.agent.id', $agent->id)
            ->assertJsonPath('data.command.warehouse.id', $warehouse->id);
        $commandId = $created->json('data.command.id');
        $this->assertDatabaseCount('inbound_tasks', 1);
        $task = InboundTask::query()->firstOrFail();
        $this->assertSame($agent->id, $task->created_by);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $agent->id,
            'action' => 'agent.command.create',
            'target_type' => 'agent_command',
            'target_id' => $commandId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $agent->id,
            'action' => 'agent.command.complete',
            'target_type' => 'agent_command',
            'target_id' => $commandId,
        ]);

        $this->postJson('/api/v1/agent-commands', $payload)
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.command.id', $commandId);
        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'agent.command.complete')
            ->where('target_id', $commandId)
            ->count());

        $this->getJson('/api/v1/agent-commands?'.http_build_query([
            'agent_id' => $agent->id,
            'warehouse_id' => $warehouse->id,
            'action' => 'aggregate_inbound_tasks',
            'status' => 'completed',
        ]))->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $commandId);

        $otherAgent = $this->agentUser([$warehouse->id]);
        Sanctum::actingAs($otherAgent);
        $this->getJson('/api/v1/agent-commands?agent_id='.$agent->id)->assertForbidden();
        $this->getJson("/api/v1/agent-commands/{$commandId}")->assertForbidden();

        $viewer = $this->userWithPermissions(['agent.command.view'], [$warehouse->id]);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/agent-commands?action=aggregate_inbound_tasks')->assertOk();
        $this->getJson("/api/v1/agent-commands/{$commandId}")
            ->assertOk()
            ->assertJsonPath('data.command.id', $commandId);

        $otherWarehouse = Warehouse::factory()->create();
        $scopedViewer = $this->userWithPermissions(['agent.command.view'], [$otherWarehouse->id]);
        Sanctum::actingAs($scopedViewer);
        $this->getJson("/api/v1/agent-commands/{$commandId}")->assertForbidden();
        $this->getJson('/api/v1/agent-commands')->assertOk()->assertJsonPath('meta.total', 0);

        $humanWithoutRun = $this->userWithPermissions([], [$warehouse->id]);
        Sanctum::actingAs($humanWithoutRun);
        $this->postJson('/api/v1/agent-commands', [
            'agent_id' => $agent->id,
            'action' => 'aggregate_inbound_tasks',
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-agent-command-human-denied',
        ])->assertForbidden();
    }

    public function test_failed_agent_command_enters_manual_queue_and_can_be_resolved_with_audit(): void
    {
        $warehouse = Warehouse::factory()->create();
        $agent = $this->agentUser([$warehouse->id]);
        Sanctum::actingAs($agent);
        $created = $this->postJson('/api/v1/agent-commands', [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-agent-command-no-grant',
        ])->assertCreated()
            ->assertJsonPath('data.command.status', 'manual')
            ->assertJsonPath('data.command.error_code', 'permission_denied')
            ->assertJsonPath('data.command.attempts', 1)
            ->assertJsonPath('data.command.manual_item.status', 'open')
            ->assertJsonPath('data.command.manual_item.error_code', 'permission_denied');
        $commandId = $created->json('data.command.id');
        $manualId = $created->json('data.command.manual_item.id');
        $this->assertDatabaseCount('agent_manual_items', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $agent->id,
            'action' => 'agent.command.fail',
            'target_type' => 'agent_command',
            'target_id' => $commandId,
        ]);

        $viewer = $this->userWithPermissions(['agent.manual.view', 'agent.command.view'], [$warehouse->id]);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/agent-manual-items?'.http_build_query([
            'warehouse_id' => $warehouse->id,
            'status' => 'open',
            'action' => 'aggregate_inbound_tasks',
            'agent_id' => $agent->id,
            'error_code' => 'permission_denied',
        ]))->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $manualId)
            ->assertJsonPath('data.0.command.id', $commandId)
            ->assertJsonPath('data.0.agent.id', $agent->id);
        $this->getJson("/api/v1/agent-manual-items/{$manualId}")
            ->assertOk()
            ->assertJsonPath('data.manual_item.id', $manualId)
            ->assertJsonPath('data.manual_item.context.payload', []);
        $this->getJson("/api/v1/agent-manual-items/{$manualId}")
            ->assertOk()
            ->assertJsonPath('data.manual_item.status', 'open');

        $resolver = $this->userWithPermissions(
            ['agent.manual.view', 'agent.manual.resolve'],
            [$warehouse->id],
        );
        Sanctum::actingAs($resolver);
        $this->postJson("/api/v1/agent-manual-items/{$manualId}/resolve", [
            'note' => '已核实授权缺失并通知管理员',
        ])->assertOk()
            ->assertJsonPath('data.manual_item.status', 'resolved')
            ->assertJsonPath('data.manual_item.resolution_note', '已核实授权缺失并通知管理员')
            ->assertJsonPath('data.manual_item.resolved_by', $resolver->id);
        $this->postJson("/api/v1/agent-manual-items/{$manualId}/resolve", [
            'note' => '重复处理',
        ])->assertOk()
            ->assertJsonPath('data.manual_item.resolution_note', '已核实授权缺失并通知管理员');
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'agent.manual_item.resolve')
            ->where('target_id', $manualId)
            ->count());
        $this->assertSame('resolved', AgentManualItem::query()->findOrFail($manualId)->status);
        $this->assertSame('manual', AgentCommand::query()->findOrFail($commandId)->status->value);
        $this->assertDatabaseCount('inbound_tasks', 0);

        $noResolve = $this->userWithPermissions(['agent.manual.view'], [$warehouse->id]);
        Sanctum::actingAs($noResolve);
        $this->postJson("/api/v1/agent-manual-items/{$manualId}/resolve", ['note' => '无权'])
            ->assertForbidden();

        $otherWarehouse = Warehouse::factory()->create();
        $scoped = $this->userWithPermissions(
            ['agent.manual.view', 'agent.manual.resolve'],
            [$otherWarehouse->id],
        );
        Sanctum::actingAs($scoped);
        $this->getJson("/api/v1/agent-manual-items/{$manualId}")->assertForbidden();
        $this->getJson('/api/v1/agent-manual-items')->assertOk()->assertJsonPath('meta.total', 0);

        $noView = $this->userWithPermissions([], [$warehouse->id]);
        Sanctum::actingAs($noView);
        $this->getJson('/api/v1/agent-manual-items')->assertForbidden();
    }

    public function test_queue_flag_dispatches_job_and_returns_pending_command(): void
    {
        $warehouse = Warehouse::factory()->create();
        $agent = $this->agentUser([$warehouse->id]);
        $grantAdmin = $this->userWithPermissions(['system.agent.authorization.manage']);
        app(AgentAuthorizationService::class)->grant($grantAdmin, [
            'user_id' => $agent->id,
            'warehouse_id' => $warehouse->id,
            'action' => AgentAction::AggregateInboundTasks->value,
            'max_quantity' => '10.000',
        ]);
        Queue::fake([ExecuteAgentCommandJob::class]);
        Sanctum::actingAs($agent);
        $response = $this->postJson('/api/v1/agent-commands', [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-agent-command-queued',
            'queue' => true,
        ])->assertStatus(202)
            ->assertJsonPath('data.queued', true)
            ->assertJsonPath('data.command.status', 'pending');
        $commandId = $response->json('data.command.id');
        Queue::assertPushed(
            ExecuteAgentCommandJob::class,
            fn (ExecuteAgentCommandJob $job): bool => $job->commandId === $commandId,
        );
        $this->assertSame('pending', AgentCommand::query()->findOrFail($commandId)->status->value);
        $this->assertDatabaseCount('agent_manual_items', 0);
        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertFalse(AuditLog::query()->where('action', 'agent.command.complete')->exists());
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

    private function admin(): User
    {
        return $this->adminUser ??= $this->superAdmin();
    }

    private ?User $adminUser = null;
}
