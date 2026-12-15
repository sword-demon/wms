<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\InboundTask;
use App\Models\InboundTaskEvent;
use App\Models\InboundTaskSource;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use App\Services\InboundTaskService;
use App\Support\Quantity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class InboundTaskServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_published_rule_version_content_cannot_be_mutated(): void
    {
        $rule = $this->publishInboundTaskRule();

        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('已发布的规则版本内容不可修改');

        $rule->update(['rules' => array_replace($rule->rules, ['group_by' => ['item_id']])]);
    }

    public function test_task_events_are_append_only(): void
    {
        $event = InboundTaskEvent::factory()->create();

        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('入库任务执行历史不可修改');

        $event->update(['quantity' => '1.000']);
    }

    public function test_aggregate_idempotency_key_replays_original_result_after_cancellation(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule();
        $this->approvedInboundLine($warehouse, $item, $lot, $location, '10.000');
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view', 'inbound.task.cancel'],
            [$warehouse->id],
        );
        $service = app(InboundTaskService::class);

        $first = $service->aggregate($actor, $warehouse->id, null, 'aggregate-command-1');
        $task = $first['tasks']->first();
        $this->assertFalse($first['replayed']);
        $service->cancel($actor, $task, '重放前取消');
        $replay = $service->aggregate($actor, $warehouse->id, null, 'aggregate-command-1');

        $this->assertTrue($replay['replayed']);
        $this->assertCount(1, $replay['tasks']);
        $this->assertSame($task->id, $replay['tasks']->first()->id);
        $this->assertSame('cancelled', $replay['tasks']->first()->status->value);
        $this->assertDatabaseCount('inbound_tasks', 1);

        try {
            $service->aggregate($actor, null, null, 'aggregate-command-1');
            $this->fail('相同幂等键用于不同聚合请求应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('幂等键已用于不同的入库任务聚合请求', $exception->getMessage());
        }
    }

    public function test_cancel_idempotency_key_is_bound_to_one_task(): void
    {
        $warehouse = Warehouse::factory()->create();
        $rule = $this->publishInboundTaskRule();
        $actor = $this->userWithPermissions(
            ['inbound.task.view', 'inbound.task.cancel'],
            [$warehouse->id],
        );
        $firstTask = InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $actor->id,
        ]);
        $secondTask = InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $actor->id,
        ]);
        $service = app(InboundTaskService::class);
        $service->cancel($actor, $firstTask, '取消', 'cancel-key-1');

        $this->expectException(BusinessRuleException::class);
        $this->expectExceptionMessage('幂等键已用于其他任务操作');

        $service->cancel($actor, $secondTask, '取消', 'cancel-key-1');
    }

    public function test_aggregates_only_approved_non_opening_inbound_lines_within_rule_boundaries(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $rule = $this->publishInboundTaskRule(['eligible_biz_types' => ['purchase_inbound']]);
        $firstLine = $this->approvedInboundLine($warehouse, $item, $lot, $location, '5.000');
        $secondLine = $this->approvedInboundLine($warehouse, $item, $lot, $location, '3.000');

        $draft = Document::factory()->inbound()->create(['warehouse_id' => $warehouse->id]);
        DocumentLine::factory()->for($draft)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '7.000',
        ]);
        $opening = Document::factory()->inbound()->approved()->opening()->create([
            'warehouse_id' => $warehouse->id,
        ]);
        DocumentLine::factory()->for($opening)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '9.000',
        ]);
        $this->approvedInboundLine($warehouse, $item, $lot, $location, '4.000', [
            'biz_type' => 'production_inbound',
        ]);
        $otherWarehouse = Warehouse::factory()->create();
        $otherLocation = Location::factory()->for($otherWarehouse)->create();
        $this->approvedInboundLine($otherWarehouse, $item, $lot, $otherLocation, '6.000');

        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );

        $result = app(InboundTaskService::class)->aggregate($actor, $warehouse->id);

        $this->assertCount(1, $result['tasks']);
        $this->assertSame(2, $result['eligible_lines']);
        $task = $result['tasks']->first();
        $this->assertSame('8.000', $task->planned_quantity);
        $this->assertSame('0.000', $task->completed_quantity);
        $this->assertSame('0.000', $task->cancelled_quantity);
        $this->assertSame('8.000', $task->remaining_quantity);
        $this->assertSame($rule->id, $task->rule_version_id);
        $this->assertSame('pending', $task->status->value);
        $this->assertSame('aggregation', $task->origin->value);
        $this->assertSame(['biz_type', 'partner_id', 'item_id', 'lot_id', 'location_id'], array_keys($task->grouping));
        $this->assertSame('purchase_inbound', $task->grouping['biz_type']);
        $this->assertSame($item->id, $task->grouping['item_id']);

        $task->load('sources');
        $this->assertSame([$firstLine->id, $secondLine->id], $task->sources->pluck('document_line_id')->all());
        $this->assertSame(['5.000', '3.000'], $task->sources->pluck('planned_quantity')->all());
        $this->assertDatabaseHas('inbound_task_events', [
            'inbound_task_id' => $task->id,
            'event_type' => 'created',
            'quantity' => '8.000',
            'actor_id' => $actor->id,
        ]);
    }

    public function test_repeated_aggregation_and_explicit_split_enforce_source_quantity(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule();
        $line = $this->approvedInboundLine($warehouse, $item, $lot, $location, '10.000');
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );
        $service = app(InboundTaskService::class);

        $firstRun = $service->aggregate($actor, $warehouse->id);
        $secondRun = $service->aggregate($actor, $warehouse->id);

        $this->assertCount(1, $firstRun['tasks']);
        $this->assertCount(0, $secondRun['tasks']);
        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertSame([$line->id], $firstRun['tasks']->first()->sources()->pluck('document_line_id')->all());

        $splitLine = $this->approvedInboundLine(
            $warehouse,
            $item,
            Lot::factory()->for($item)->create(),
            $location,
            '10.000',
        );

        try {
            $service->createSplit($actor, [
                'warehouse_id' => $warehouse->id,
                'idempotency_key' => 'over-allocated',
                'sources' => [['document_line_id' => $line->id, 'quantity' => '1.000']],
            ]);
            $this->fail('超出已聚合来源数量的显式拆分应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('超过来源明细可分配数量', $exception->getMessage());
        }

        $splitA = $service->createSplit($actor, [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'split-a',
            'sources' => [['document_line_id' => $splitLine->id, 'quantity' => '4.000']],
        ]);
        $replayed = $service->createSplit($actor, [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'split-a',
            'sources' => [['document_line_id' => $splitLine->id, 'quantity' => '4.000']],
        ]);
        $splitB = $service->createSplit($actor, [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'split-b',
            'sources' => [['document_line_id' => $splitLine->id, 'quantity' => '6.000']],
        ]);

        $this->assertSame($splitA->id, $replayed->id);
        $this->assertNotSame($splitA->id, $splitB->id);
        $this->assertSame('explicit_split', $splitA->origin->value);
        $this->assertSame('explicit_split', $splitB->origin->value);
        $this->assertSame('4.000', $splitA->planned_quantity);
        $this->assertSame('6.000', $splitB->planned_quantity);
        $this->assertSame('10.000', Quantity::normalize((string) InboundTaskSource::query()
            ->where('document_line_id', $splitLine->id)
            ->sum('planned_quantity')));

        try {
            $service->createSplit($actor, [
                'warehouse_id' => $warehouse->id,
                'idempotency_key' => 'split-over',
                'sources' => [['document_line_id' => $splitLine->id, 'quantity' => '0.001']],
            ]);
            $this->fail('显式拆分总和超过来源明细数量应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('超过来源明细可分配数量', $exception->getMessage());
        }

        $this->assertDatabaseCount('inbound_tasks', 3);
        $this->assertDatabaseCount('inbound_task_sources', 3);
    }

    public function test_rule_quantity_boundary_splits_large_group_into_bounded_tasks(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule(['max_planned_quantity' => '5.000']);
        $firstLine = $this->approvedInboundLine($warehouse, $item, $lot, $location, '4.000');
        $secondLine = $this->approvedInboundLine($warehouse, $item, $lot, $location, '8.000');
        $actor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view'],
            [$warehouse->id],
        );

        $result = app(InboundTaskService::class)->aggregate($actor, $warehouse->id);
        $tasks = $result['tasks']->sortBy('id')->values();

        $this->assertCount(3, $tasks);
        $this->assertSame(['5.000', '5.000', '2.000'], $tasks->pluck('planned_quantity')->all());
        $this->assertSame('4.000', Quantity::normalize((string) InboundTaskSource::query()
            ->where('document_line_id', $firstLine->id)
            ->sum('planned_quantity')));
        $this->assertSame('8.000', Quantity::normalize((string) InboundTaskSource::query()
            ->where('document_line_id', $secondLine->id)
            ->sum('planned_quantity')));
        $this->assertSame('12.000', Quantity::normalize((string) InboundTaskSource::query()->sum('planned_quantity')));
    }

    public function test_assignment_uses_least_active_workload_then_smallest_id_and_skips_ineligible_operators(): void
    {
        $warehouse = Warehouse::factory()->create();
        $rule = $this->publishInboundTaskRule();
        $supervisor = $this->userWithPermissions(
            ['inbound.task.assign', 'inbound.task.view'],
            [$warehouse->id],
        );
        $inactive = $this->userWithPermissions(['inbound.task.execute'], [$warehouse->id]);
        $inactive->update(['is_active' => false]);
        $withoutWarehouse = $this->userWithPermissions(['inbound.task.execute'], []);
        $withoutExecute = $this->userWithPermissions(['inbound.task.view'], [$warehouse->id]);
        $firstOperator = $this->userWithPermissions(
            ['inbound.task.execute', 'inbound.task.view'],
            [$warehouse->id],
        );
        $secondOperator = $this->userWithPermissions(
            ['inbound.task.execute', 'inbound.task.view'],
            [$warehouse->id],
        );
        $service = app(InboundTaskService::class);

        $makeTask = fn (): InboundTask => InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $supervisor->id,
        ]);

        $first = $service->assign($supervisor, $makeTask());
        $second = $service->assign($supervisor, $makeTask());
        $third = $service->assign($supervisor, $makeTask());

        $this->assertSame($firstOperator->id, $first->assigned_to);
        $this->assertSame($secondOperator->id, $second->assigned_to);
        $this->assertSame($firstOperator->id, $third->assigned_to);
        $this->assertNotContains($inactive->id, [$first->assigned_to, $second->assigned_to, $third->assigned_to]);
        $this->assertNotContains($withoutWarehouse->id, [$first->assigned_to, $second->assigned_to, $third->assigned_to]);
        $this->assertNotContains($withoutExecute->id, [$first->assigned_to, $second->assigned_to, $third->assigned_to]);
        $this->assertSame('assigned', $first->status->value);

        $eventsBeforeReplay = InboundTaskEvent::query()->where('inbound_task_id', $first->id)->count();
        $replayed = $service->assign($supervisor, $first->fresh());

        $this->assertSame($firstOperator->id, $replayed->assigned_to);
        $this->assertSame(
            $eventsBeforeReplay,
            InboundTaskEvent::query()->where('inbound_task_id', $first->id)->count(),
        );

        $pendingTask = $makeTask();

        try {
            $service->assign($supervisor, $pendingTask, $withoutWarehouse->id);
            $this->fail('无仓库授权的操作员不应被分配任务');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('接单授权', $exception->getMessage());
        }

        $this->assertSame('pending', $pendingTask->fresh()->status->value);
        $this->assertNull($pendingTask->fresh()->assigned_to);

        $taskForSuperAdmin = $makeTask();

        try {
            $service->assign($supervisor, $taskForSuperAdmin, $rule->creator->id);
            $this->fail('超级管理员不参与入库任务接单');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('超级管理员不参与', $exception->getMessage());
        }

        $this->assertSame('pending', $taskForSuperAdmin->fresh()->status->value);
    }

    public function test_partial_progress_cancel_and_replan_preserve_history_and_source_totals(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule();
        $line = $this->approvedInboundLine($warehouse, $item, $lot, $location, '10.000');
        $supervisor = $this->userWithPermissions(
            ['inbound.task.create', 'inbound.task.view', 'inbound.task.assign', 'inbound.task.cancel'],
            [$warehouse->id],
        );
        $operator = $this->userWithPermissions(
            ['inbound.task.execute', 'inbound.task.view'],
            [$warehouse->id],
        );
        $service = app(InboundTaskService::class);
        $task = $service->aggregate($supervisor, $warehouse->id)['tasks']->first();
        $task = $service->assign($supervisor, $task);
        $this->assertSame($operator->id, $task->assigned_to);

        $partial = $service->progress($operator, $task, '4.000', 'progress-1');
        $replayedProgress = $service->progress($operator, $partial, '4.000', 'progress-1');

        $this->assertSame('partially_completed', $partial->status->value);
        $this->assertSame('4.000', $partial->completed_quantity);
        $this->assertSame('6.000', $partial->remaining_quantity);
        $this->assertSame('4.000', $replayedProgress->completed_quantity);
        $this->assertDatabaseCount('inbound_task_events', 3);

        try {
            $service->progress($operator, $partial, '7.000', 'progress-over');
            $this->fail('完成数量不能超过任务剩余数量');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不能超过任务剩余数量', $exception->getMessage());
        }

        $cancelled = $service->cancel($supervisor, $partial, '现场取消', 'cancel-1');
        $replayedCancel = $service->cancel($supervisor, $cancelled, '现场取消', 'cancel-1');

        $this->assertSame('cancelled', $cancelled->status->value);
        $this->assertSame('4.000', $cancelled->completed_quantity);
        $this->assertSame('6.000', $cancelled->cancelled_quantity);
        $this->assertSame('0.000', $cancelled->remaining_quantity);
        $this->assertSame('cancelled', $replayedCancel->status->value);
        $eventTypes = InboundTaskEvent::query()
            ->where('inbound_task_id', $task->id)
            ->orderBy('id')
            ->pluck('event_type')
            ->all();
        $this->assertSame(['created', 'assigned', 'progress_recorded', 'cancelled'], $eventTypes);

        $source = InboundTaskSource::query()->where('inbound_task_id', $task->id)->firstOrFail();
        $this->assertSame($line->id, $source->document_line_id);
        $this->assertSame('10.000', $source->planned_quantity);
        $this->assertSame('4.000', $source->completed_quantity);
        $this->assertSame('6.000', $source->cancelled_quantity);
        $this->assertSame('0.000', $source->remaining_quantity);

        $replanned = $service->aggregate($supervisor, $warehouse->id);
        $this->assertCount(1, $replanned['tasks']);
        $newTask = $replanned['tasks']->first();
        $this->assertSame('6.000', $newTask->planned_quantity);
        $this->assertSame('pending', $newTask->status->value);
        $this->assertSame('pending', InboundTask::query()->findOrFail($newTask->id)->status->value);
        $this->assertDatabaseCount('inbound_tasks', 2);
    }
}
