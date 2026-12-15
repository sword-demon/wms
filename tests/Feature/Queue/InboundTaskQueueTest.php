<?php

namespace Tests\Feature\Queue;

use App\Jobs\AssignInboundTaskJob;
use App\Jobs\PlanInboundTasksJob;
use App\Models\InboundTask;
use App\Models\InboundTaskManualItem;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use App\Services\InboundTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class InboundTaskQueueTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_aggregate_job_replay_does_not_duplicate_tasks_or_events(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule();
        $line = $this->approvedInboundLine($warehouse, $item, $lot, $location, '5.000');
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );

        PlanInboundTasksJob::dispatch($actor->id, $warehouse->id);
        PlanInboundTasksJob::dispatch($actor->id, $warehouse->id);

        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertDatabaseCount('inbound_task_events', 1);
        $task = InboundTask::query()->with('sources')->firstOrFail();
        $this->assertSame('5.000', $task->planned_quantity);
        $source = $task->sources->first();
        $this->assertNotNull($source);
        $this->assertSame($line->id, $source->document_line_id);
        $this->assertDatabaseCount('audit_logs', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'inbound.task.aggregate',
            'target_type' => null,
            'target_id' => null,
        ]);
    }

    public function test_assign_job_replay_does_not_reassign_or_duplicate_events(): void
    {
        $warehouse = Warehouse::factory()->create();
        $rule = $this->publishInboundTaskRule();
        $supervisor = $this->userWithPermissions(
            ['inbound.task.view', 'inbound.task.assign'],
            [$warehouse->id],
        );
        $operator = $this->userWithPermissions(
            ['inbound.task.execute', 'inbound.task.view'],
            [$warehouse->id],
        );
        $task = InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $supervisor->id,
        ]);

        AssignInboundTaskJob::dispatch($task->id, $supervisor->id);
        AssignInboundTaskJob::dispatch($task->id, $supervisor->id);

        $task->refresh();
        $this->assertSame($operator->id, $task->assigned_to);
        $this->assertSame($supervisor->id, $task->assigned_by);
        $this->assertSame('assigned', $task->status->value);
        $this->assertSame(1, $task->events()->where('event_type', 'assigned')->count());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $supervisor->id,
            'action' => 'inbound.task.assign',
            'target_type' => 'inbound_task',
            'target_id' => $task->id,
        ]);
        $this->assertSame(1, $task->events()->count());
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_failed_planning_job_enters_manual_queue_once(): void
    {
        $warehouse = Warehouse::factory()->create();
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );

        PlanInboundTasksJob::dispatch($actor->id, $warehouse->id);
        PlanInboundTasksJob::dispatch($actor->id, $warehouse->id);

        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertDatabaseCount('inbound_task_manual_items', 1);
        $item = InboundTaskManualItem::query()->firstOrFail();
        $this->assertSame('aggregate_inbound_tasks', $item->command);
        $this->assertSame('open', $item->status);
        $this->assertSame($warehouse->id, $item->warehouse_id);
        $this->assertSame($actor->id, $item->actor_id);
        $this->assertSame(2, $item->attempts);
        $this->assertStringContainsString('尚未发布入库任务聚合规则', $item->error);
        $this->assertSame($warehouse->id, $item->context['warehouse_id'] ?? null);
    }

    public function test_failed_assignment_job_enters_manual_queue_once(): void
    {
        $warehouse = Warehouse::factory()->create();
        $rule = $this->publishInboundTaskRule();
        $supervisor = $this->userWithPermissions(
            ['inbound.task.view', 'inbound.task.assign'],
            [$warehouse->id],
        );
        $task = InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $supervisor->id,
        ]);

        AssignInboundTaskJob::dispatch($task->id, $supervisor->id);
        AssignInboundTaskJob::dispatch($task->id, $supervisor->id);

        $this->assertSame('pending', $task->fresh()->status->value);
        $this->assertNull($task->fresh()->assigned_to);
        $this->assertDatabaseCount('inbound_task_manual_items', 1);
        $item = InboundTaskManualItem::query()->firstOrFail();
        $this->assertSame('assign_inbound_task', $item->command);
        $this->assertSame('open', $item->status);
        $this->assertSame($task->id, $item->inbound_task_id);
        $this->assertSame($warehouse->id, $item->warehouse_id);
        $this->assertStringContainsString('没有可接单的操作员', $item->error);
    }

    public function test_queue_aggregation_endpoint_dispatches_job_without_running_it(): void
    {
        $warehouse = Warehouse::factory()->create();
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );
        Sanctum::actingAs($actor);
        Queue::fake([PlanInboundTasksJob::class]);

        $this->postJson('/api/v1/inbound-tasks/aggregate', [
            'warehouse_id' => $warehouse->id,
            'queue' => true,
            'idempotency_key' => 'queued-1',
        ])->assertStatus(202)
            ->assertJsonPath('data.queued', true);

        Queue::assertPushed(
            PlanInboundTasksJob::class,
            fn (PlanInboundTasksJob $job): bool => $job->actorId === $actor->id
                && $job->warehouseId === $warehouse->id
                && $job->idempotencyKey === 'queued-1',
        );
        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertDatabaseCount('inbound_task_events', 0);
    }

    public function test_aggregate_job_replay_after_cancellation_returns_original_result(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule();
        $this->approvedInboundLine($warehouse, $item, $lot, $location, '6.000');
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view', 'inbound.task.cancel'],
            [$warehouse->id],
        );

        PlanInboundTasksJob::dispatch($actor->id, $warehouse->id, null, 'job-command-1');
        $task = InboundTask::query()->firstOrFail();
        app(InboundTaskService::class)->cancel($actor, $task, '队列重放前取消');
        PlanInboundTasksJob::dispatch($actor->id, $warehouse->id, null, 'job-command-1');

        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertSame('cancelled', $task->fresh()->status->value);
        $this->assertDatabaseCount('inbound_task_events', 2);
    }

    public function test_exhausted_job_records_last_error_with_attempts_in_manual_queue(): void
    {
        $warehouse = Warehouse::factory()->create();
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );
        $job = new PlanInboundTasksJob($actor->id, $warehouse->id);
        $job->withFakeQueueInteractions();
        $job->job->attempts = 3;

        $job->failed(new \RuntimeException('队列超时'));
        $job->failed(new \RuntimeException('队列超时'));

        $this->assertDatabaseCount('inbound_task_manual_items', 1);
        $item = InboundTaskManualItem::query()->firstOrFail();
        $this->assertSame('open', $item->status);
        $this->assertSame($actor->id, $item->actor_id);
        $this->assertSame('队列超时', $item->error);
        $this->assertSame(6, $item->attempts);
    }

    public function test_queue_aggregation_rejects_warehouse_without_access_before_dispatch(): void
    {
        $warehouse = Warehouse::factory()->create();
        $actor = $this->userWithPermissions(['inbound.task.create', 'inbound.task.view'], []);
        Sanctum::actingAs($actor);
        Queue::fake([PlanInboundTasksJob::class]);

        $this->postJson('/api/v1/inbound-tasks/aggregate', [
            'warehouse_id' => $warehouse->id,
            'queue' => true,
        ])->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('inbound_task_manual_items', 0);
    }

    public function test_jobs_define_bounded_retries_and_backoff(): void
    {
        $aggregateJob = new PlanInboundTasksJob(1, 2, 3, 'key');
        $assignJob = new AssignInboundTaskJob(1, 2);

        $this->assertSame(3, $aggregateJob->tries);
        $this->assertSame([10, 60], $aggregateJob->backoff);
        $this->assertSame(3, $assignJob->tries);
        $this->assertSame([10, 60], $assignJob->backoff);
    }
}
