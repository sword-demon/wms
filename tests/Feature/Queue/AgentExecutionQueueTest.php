<?php

namespace Tests\Feature\Queue;

use App\Enums\AgentAction;
use App\Enums\AgentCommandStatus;
use App\Jobs\ExecuteAgentCommandJob;
use App\Models\AgentManualItem;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AgentAuthorizationService;
use App\Services\AgentExecutionService;
use App\Services\InboundTaskService;
use App\Support\AgentExecutionGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class AgentExecutionQueueTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_permanent_business_failure_in_job_marks_manual_without_retry(): void
    {
        config(['agent.execution.queue.tries' => 4, 'agent.execution.queue.backoff' => [5, 30]]);
        $warehouse = Warehouse::factory()->create();
        $agent = $this->agentUser([$warehouse->id]);
        $this->grant($this->grantAdmin(), $agent, $warehouse, 'aggregate_inbound_tasks', '10.000');
        $service = app(AgentExecutionService::class);
        Queue::fake([ExecuteAgentCommandJob::class]);
        $command = $service->submit($agent, [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-queue-permanent-failure',
            'queue' => true,
        ])['command'];
        Queue::assertPushed(ExecuteAgentCommandJob::class, function (ExecuteAgentCommandJob $job) use ($command): bool {
            return $job->commandId === $command->id
                && $job->tries === 4
                && $job->backoff === [5, 30];
        });

        $job = new ExecuteAgentCommandJob($command->id);
        $job->handle(app(AgentExecutionService::class));

        $fresh = $command->fresh();
        $this->assertSame(AgentCommandStatus::Manual, $fresh->status);
        $this->assertSame('business_conflict', $fresh->error_code);
        $this->assertSame(1, $fresh->attempts);
        $this->assertNotNull($fresh->finished_at);
        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertDatabaseCount('agent_manual_items', 1);
        $manual = AgentManualItem::query()->firstOrFail();
        $this->assertSame('open', $manual->status);
        $this->assertSame(1, $manual->attempts);
        $this->assertSame('business_conflict', $manual->error_code);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $agent->id,
            'action' => 'agent.command.fail',
            'target_type' => 'agent_command',
            'target_id' => $command->id,
        ]);
    }

    public function test_transient_failure_is_retried_and_then_completes_idempotently(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule([], $this->admin());
        $this->approvedInboundLine($warehouse, $item, $lot, $location, '6.000');
        $agent = $this->agentUser([$warehouse->id]);
        $this->grant($this->grantAdmin(), $agent, $warehouse, 'aggregate_inbound_tasks', '6.000');
        $realInbound = app(InboundTaskService::class);
        $flakyInbound = new class($realInbound) extends InboundTaskService
        {
            public int $aggregateCalls = 0;

            public function __construct(private readonly InboundTaskService $real) {}

            public function suggest(
                User $actor,
                ?int $warehouseId = null,
                ?int $ruleVersionId = null,
                ?AgentExecutionGrant $grant = null,
            ): array {
                return $this->real->suggest($actor, $warehouseId, $ruleVersionId, $grant);
            }

            public function aggregate(
                User $actor,
                ?int $warehouseId = null,
                ?int $ruleVersionId = null,
                ?string $idempotencyKey = null,
                ?AgentExecutionGrant $grant = null,
            ): array {
                $this->aggregateCalls++;

                if ($this->aggregateCalls === 1) {
                    throw new RuntimeException('模拟瞬时数据库连接故障');
                }

                return $this->real->aggregate($actor, $warehouseId, $ruleVersionId, $idempotencyKey, $grant);
            }
        };
        $this->app->instance(InboundTaskService::class, $flakyInbound);
        $service = app(AgentExecutionService::class);
        Queue::fake([ExecuteAgentCommandJob::class]);
        $command = $service->submit($agent, [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-queue-transient-retry',
            'queue' => true,
        ])['command'];
        $this->assertSame(AgentCommandStatus::Pending, $command->status);

        $job = new ExecuteAgentCommandJob($command->id);

        try {
            $job->handle(app(AgentExecutionService::class));
            $this->fail('瞬时故障应向上抛出以触发队列重试');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('瞬时', $exception->getMessage());
        }

        $processing = $command->fresh();
        $this->assertSame(AgentCommandStatus::Processing, $processing->status);
        $this->assertSame(1, $processing->attempts);
        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertDatabaseCount('agent_manual_items', 0);
        $this->assertSame(1, $flakyInbound->aggregateCalls);

        $retryJob = new ExecuteAgentCommandJob($command->id);
        $retryJob->handle(app(AgentExecutionService::class));
        $completed = $command->fresh();
        $this->assertSame(AgentCommandStatus::Completed, $completed->status);
        $this->assertSame(2, $completed->attempts);
        $this->assertNull($completed->error_code);
        $this->assertSame(1, $completed->result['task_count']);
        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertDatabaseCount('agent_manual_items', 0);
        $this->assertSame(2, $flakyInbound->aggregateCalls);

        (new ExecuteAgentCommandJob($command->id))->handle(app(AgentExecutionService::class));
        $this->assertSame(2, $flakyInbound->aggregateCalls);
        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'agent.command.complete')
            ->where('target_id', $command->id)
            ->count());
    }

    public function test_exhausted_queue_job_records_terminal_state_attempts_last_error_and_manual_entry(): void
    {
        config(['agent.execution.queue.tries' => 4, 'agent.execution.queue.backoff' => [5, 30]]);
        $warehouse = Warehouse::factory()->create();
        $agent = $this->agentUser([$warehouse->id]);
        $this->grant($this->grantAdmin(), $agent, $warehouse, 'aggregate_inbound_tasks', '10.000');
        Queue::fake([ExecuteAgentCommandJob::class]);
        $command = app(AgentExecutionService::class)->submit($agent, [
            'action' => AgentAction::AggregateInboundTasks->value,
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'agent-queue-exhausted',
            'queue' => true,
        ])['command'];
        $command->update(['status' => AgentCommandStatus::Processing, 'attempts' => 4]);
        $job = new ExecuteAgentCommandJob($command->id);
        $job->withFakeQueueInteractions();
        $job->job->attempts = 4;
        $job->failed(new RuntimeException('队列重试耗尽：下游超时'));
        $job->failed(new RuntimeException('队列重试耗尽：下游超时'));

        $fresh = $command->fresh();
        $this->assertSame(AgentCommandStatus::Manual, $fresh->status);
        $this->assertSame('queue_exhausted', $fresh->error_code);
        $this->assertStringContainsString('下游超时', (string) $fresh->error_message);
        $this->assertSame(4, $fresh->attempts);
        $this->assertNotNull($fresh->finished_at);
        $this->assertDatabaseCount('agent_manual_items', 1);
        $manual = AgentManualItem::query()->firstOrFail();
        $this->assertSame('open', $manual->status);
        $this->assertSame(4, $manual->attempts);
        $this->assertSame('queue_exhausted', $manual->error_code);
        $this->assertStringContainsString('下游超时', (string) $manual->last_error);
        $this->assertSame('agent-queue-exhausted', $manual->context['idempotency_key']);
        $this->assertDatabaseCount('inbound_tasks', 0);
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
    ): void {
        app(AgentAuthorizationService::class)->grant($admin, [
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

    private ?User $adminUser = null;
}
