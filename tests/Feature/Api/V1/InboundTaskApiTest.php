<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\InboundTask;
use App\Models\InboundTaskEvent;
use App\Models\InboundTaskManualItem;
use App\Models\InboundTaskSource;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Support\Quantity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class InboundTaskApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_aggregation_endpoint_is_idempotent_and_scopes_tasks_by_warehouse(): void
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
        Sanctum::actingAs($actor);

        $first = $this->postJson('/api/v1/inbound-tasks/aggregate', ['warehouse_id' => $warehouse->id])
            ->assertCreated()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.tasks.0.status', 'pending')
            ->assertJsonPath('data.tasks.0.planned_quantity', '5.000')
            ->assertJsonPath('data.tasks.0.sources.0.document_line_id', $line->id)
            ->assertJsonPath('data.rule_version.version', 1);
        $taskId = $first->json('data.tasks.0.id');

        $second = $this->postJson('/api/v1/inbound-tasks/aggregate', ['warehouse_id' => $warehouse->id])
            ->assertOk()
            ->assertJsonPath('data.created_count', 0)
            ->assertJsonPath('data.tasks', []);

        $this->assertSame([], $second->json('data.tasks'));
        $this->assertDatabaseCount('inbound_tasks', 1);
        $this->assertDatabaseCount('inbound_task_events', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'inbound.task.aggregate',
            'target_type' => 'inbound_task',
            'target_id' => $taskId,
        ]);

        $this->getJson("/api/v1/inbound-tasks/{$taskId}")
            ->assertOk()
            ->assertJsonPath('data.task.sources.0.document.doc_no', Document::query()->findOrFail($line->document_id)->doc_no)
            ->assertJsonPath('data.task.events.0.event_type', 'created');
        $this->getJson('/api/v1/inbound-tasks')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        Sanctum::actingAs($this->userWithPermissions(['inbound.task.view'], []));

        $this->getJson("/api/v1/inbound-tasks/{$taskId}")->assertForbidden();
        $this->getJson('/api/v1/inbound-tasks')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_rule_versions_are_validated_published_and_listed(): void
    {
        $manager = $this->userWithPermissions(['inbound.task.rule.manage', 'inbound.task.view']);
        Sanctum::actingAs($manager);
        $payload = [
            'rules' => [
                'group_by' => ['item_id', 'lot_id', 'location_id'],
                'eligible_biz_types' => ['purchase_inbound', 'return_inbound'],
                'max_source_age_hours' => 24,
                'max_planned_quantity' => '25.5',
            ],
            'note' => '初始规则',
        ];

        $this->postJson('/api/v1/inbound-task-rules', $payload)
            ->assertCreated()
            ->assertJsonPath('data.rule_version.strategy', 'inbound_aggregation')
            ->assertJsonPath('data.rule_version.version', 1)
            ->assertJsonPath('data.rule_version.status', 'published')
            ->assertJsonPath('data.rule_version.rules.max_planned_quantity', '25.500')
            ->assertJsonPath('data.rule_version.published_by', $manager->id)
            ->assertJsonPath('data.rule_version.note', '初始规则');

        $this->postJson('/api/v1/inbound-task-rules', $payload)
            ->assertCreated()
            ->assertJsonPath('data.rule_version.version', 2);

        $this->getJson('/api/v1/inbound-task-rules')
            ->assertOk()
            ->assertJsonCount(2, 'data.rule_versions')
            ->assertJsonPath('data.rule_versions.0.version', 2);

        $this->postJson('/api/v1/inbound-task-rules', [
            'rules' => [
                'group_by' => ['unsupported_field'],
                'eligible_biz_types' => ['purchase_inbound'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rules.group_by.0']);

        $this->postJson('/api/v1/inbound-task-rules', [
            'rules' => [
                'group_by' => ['item_id'],
                'unknown_key' => true,
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rules']);

        Sanctum::actingAs($this->userWithPermissions(['inbound.task.view']));

        $this->postJson('/api/v1/inbound-task-rules', $payload)->assertForbidden();
    }

    public function test_explicit_split_endpoint_validates_source_quantity_and_replays_idempotently(): void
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
        Sanctum::actingAs($actor);
        $payload = [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-split-1',
            'remark' => '现场拆分',
            'sources' => [['document_line_id' => $line->id, 'quantity' => '4']],
        ];

        $first = $this->postJson('/api/v1/inbound-tasks', $payload)
            ->assertCreated()
            ->assertJsonPath('data.task.planned_quantity', '4.000')
            ->assertJsonPath('data.task.origin', 'explicit_split')
            ->assertJsonPath('data.task.status', 'pending')
            ->assertJsonPath('data.task.remark', '现场拆分');
        $splitId = $first->json('data.task.id');

        $this->postJson('/api/v1/inbound-tasks', $payload)
            ->assertCreated()
            ->assertJsonPath('data.task.id', $splitId);
        $this->assertDatabaseCount('inbound_tasks', 1);

        $this->postJson('/api/v1/inbound-tasks', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-split-2',
            'sources' => [['document_line_id' => $line->id, 'quantity' => '6']],
        ])->assertCreated()->assertJsonPath('data.task.planned_quantity', '6.000');

        $this->postJson('/api/v1/inbound-tasks', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-split-3',
            'sources' => [['document_line_id' => $line->id, 'quantity' => '0.001']],
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '超过来源明细可分配数量'));

        $this->postJson('/api/v1/inbound-tasks', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-split-4',
            'sources' => [['document_line_id' => $line->id, 'quantity' => '0']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['sources.0.quantity']);

        $draft = Document::factory()->inbound()->create(['warehouse_id' => $warehouse->id]);
        $draftLine = DocumentLine::factory()->for($draft)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '3.000',
        ]);
        $this->postJson('/api/v1/inbound-tasks', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-split-draft',
            'sources' => [['document_line_id' => $draftLine->id, 'quantity' => '1']],
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '前置状态'));

        $this->assertDatabaseCount('inbound_tasks', 2);
        $this->assertSame('10.000', Quantity::normalize((string) InboundTaskSource::query()
            ->where('document_line_id', $line->id)
            ->sum('planned_quantity')));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'inbound.task.create',
            'target_type' => 'inbound_task',
            'target_id' => $splitId,
        ]);
    }

    public function test_suggestions_are_read_only_and_unauthorized_execution_is_forbidden(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $rule = $this->publishInboundTaskRule();
        $line = $this->approvedInboundLine($warehouse, $item, $lot, $location, '7.000');
        $viewer = $this->userWithPermissions(['inbound.task.view'], [$warehouse->id]);
        $operator = $this->userWithPermissions(
            ['inbound.task.view', 'inbound.task.execute'],
            [$warehouse->id],
        );
        Sanctum::actingAs($viewer);

        $this->getJson('/api/v1/inbound-tasks/suggestions?warehouse_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonPath('data.executed', false)
            ->assertJsonPath('data.proposed_tasks.0.planned_quantity', '7.000')
            ->assertJsonPath('data.proposed_tasks.0.sources.0.document_line_id', $line->id);

        $this->assertDatabaseCount('inbound_tasks', 0);
        $this->assertDatabaseCount('inbound_task_events', 0);
        $this->assertDatabaseCount('audit_logs', 0);

        $this->postJson('/api/v1/inbound-tasks/aggregate', ['warehouse_id' => $warehouse->id])
            ->assertForbidden();
        $this->postJson('/api/v1/inbound-tasks', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'unauthorized-split',
            'sources' => [['document_line_id' => $line->id, 'quantity' => '1.000']],
        ])->assertForbidden();

        $task = InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $viewer->id,
        ]);
        $this->getJson('/api/v1/inbound-tasks/suggestions?warehouse_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonPath('data.assignment_suggestions.0.task_id', $task->id)
            ->assertJsonPath('data.assignment_suggestions.0.proposed_user_id', $operator->id)
            ->assertJsonPath('data.assignment_suggestions.0.workload_before', 0);
        $this->assertNull($task->fresh()->assigned_to);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_partial_progress_and_cancel_endpoints_keep_execution_history(): void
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
            ['inbound.task.view', 'inbound.task.execute'],
            [$warehouse->id],
        );
        Sanctum::actingAs($supervisor);
        $taskId = $this->postJson('/api/v1/inbound-tasks/aggregate', ['warehouse_id' => $warehouse->id])
            ->assertCreated()
            ->json('data.tasks.0.id');

        $this->postJson("/api/v1/inbound-tasks/{$taskId}/assign", ['user_id' => $operator->id])
            ->assertOk()
            ->assertJsonPath('data.task.assigned_to', $operator->id)
            ->assertJsonPath('data.task.status', 'assigned');

        Sanctum::actingAs($operator);

        $this->postJson("/api/v1/inbound-tasks/{$taskId}/progress", [
            'quantity' => '4',
            'idempotency_key' => 'api-progress-1',
        ])->assertOk()
            ->assertJsonPath('data.task.status', 'partially_completed')
            ->assertJsonPath('data.task.completed_quantity', '4.000')
            ->assertJsonPath('data.task.remaining_quantity', '6.000');

        $this->postJson("/api/v1/inbound-tasks/{$taskId}/progress", [
            'quantity' => '4',
            'idempotency_key' => 'api-progress-1',
        ])->assertOk()
            ->assertJsonPath('data.task.completed_quantity', '4.000')
            ->assertJsonPath('data.task.remaining_quantity', '6.000');

        $this->assertSame(1, InboundTaskEvent::query()
            ->where('inbound_task_id', $taskId)
            ->where('event_type', 'progress_recorded')
            ->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'inbound.task.progress')->count());

        $this->postJson("/api/v1/inbound-tasks/{$taskId}/progress", [
            'quantity' => '7',
            'idempotency_key' => 'api-progress-over',
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '不能超过任务剩余数量'));
        $this->assertSame(1, AuditLog::query()->where('action', 'inbound.task.progress')->count());

        Sanctum::actingAs($supervisor);

        $this->postJson("/api/v1/inbound-tasks/{$taskId}/cancel", [
            'reason' => '现场取消',
            'idempotency_key' => 'api-cancel-1',
        ])->assertOk()
            ->assertJsonPath('data.task.status', 'cancelled')
            ->assertJsonPath('data.task.completed_quantity', '4.000')
            ->assertJsonPath('data.task.cancelled_quantity', '6.000')
            ->assertJsonPath('data.task.remaining_quantity', '0.000');

        $this->postJson("/api/v1/inbound-tasks/{$taskId}/cancel", [
            'reason' => '现场取消',
            'idempotency_key' => 'api-cancel-1',
        ])->assertOk()->assertJsonPath('data.task.status', 'cancelled');

        $this->getJson("/api/v1/inbound-tasks/{$taskId}")
            ->assertOk()
            ->assertJsonPath('data.task.sources.0.planned_quantity', '10.000')
            ->assertJsonPath('data.task.sources.0.completed_quantity', '4.000')
            ->assertJsonPath('data.task.sources.0.cancelled_quantity', '6.000')
            ->assertJsonPath('data.task.sources.0.remaining_quantity', '0.000')
            ->assertJsonCount(4, 'data.task.events')
            ->assertJsonPath('data.task.events.0.event_type', 'created')
            ->assertJsonPath('data.task.events.1.event_type', 'assigned')
            ->assertJsonPath('data.task.events.2.event_type', 'progress_recorded')
            ->assertJsonPath('data.task.events.3.event_type', 'cancelled');

        $this->assertSame($line->id, InboundTask::query()->findOrFail($taskId)->sources()->firstOrFail()->document_line_id);
        $this->assertSame(1, InboundTaskEvent::query()
            ->where('inbound_task_id', $taskId)
            ->where('event_type', 'cancelled')
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $supervisor->id,
            'action' => 'inbound.task.cancel',
            'target_type' => 'inbound_task',
            'target_id' => $taskId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $operator->id,
            'action' => 'inbound.task.progress',
            'target_type' => 'inbound_task',
            'target_id' => $taskId,
        ]);
    }

    public function test_assign_endpoint_rejects_ineligible_operators_and_is_idempotent(): void
    {
        $warehouse = Warehouse::factory()->create();
        $rule = $this->publishInboundTaskRule();
        $supervisor = $this->userWithPermissions(
            ['inbound.task.view', 'inbound.task.assign'],
            [$warehouse->id],
        );
        $withoutWarehouse = $this->userWithPermissions(['inbound.task.execute'], []);
        $inactive = $this->userWithPermissions(['inbound.task.execute'], [$warehouse->id]);
        $inactive->update(['is_active' => false]);
        $eligible = $this->userWithPermissions(
            ['inbound.task.execute', 'inbound.task.view'],
            [$warehouse->id],
        );
        $task = InboundTask::factory()->create([
            'warehouse_id' => $warehouse->id,
            'rule_version_id' => $rule->id,
            'created_by' => $supervisor->id,
        ]);
        Sanctum::actingAs($supervisor);

        $this->postJson("/api/v1/inbound-tasks/{$task->id}/assign", ['user_id' => $withoutWarehouse->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '接单授权'));
        $this->postJson("/api/v1/inbound-tasks/{$task->id}/assign", ['user_id' => $inactive->id])
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '停用'));

        $this->assertSame('pending', $task->fresh()->status->value);
        $this->assertNull($task->fresh()->assigned_to);

        $this->postJson("/api/v1/inbound-tasks/{$task->id}/assign", ['user_id' => $eligible->id])
            ->assertOk()
            ->assertJsonPath('data.task.assigned_to', $eligible->id)
            ->assertJsonPath('data.task.status', 'assigned');
        $this->postJson("/api/v1/inbound-tasks/{$task->id}/assign", ['user_id' => $eligible->id])
            ->assertOk()
            ->assertJsonPath('data.task.assigned_to', $eligible->id);

        $this->assertSame(1, InboundTaskEvent::query()
            ->where('inbound_task_id', $task->id)
            ->where('event_type', 'assigned')
            ->count());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $supervisor->id,
            'action' => 'inbound.task.assign',
            'target_id' => $task->id,
        ]);

        Sanctum::actingAs($this->userWithPermissions(['inbound.task.assign'], []));

        $this->postJson("/api/v1/inbound-tasks/{$task->id}/assign", ['user_id' => $eligible->id])
            ->assertForbidden();
    }

    public function test_manual_queue_endpoint_scopes_items_by_warehouse(): void
    {
        $firstWarehouse = Warehouse::factory()->create();
        $secondWarehouse = Warehouse::factory()->create();
        $firstItem = InboundTaskManualItem::factory()->create(['warehouse_id' => $firstWarehouse->id]);
        InboundTaskManualItem::factory()->create(['warehouse_id' => $secondWarehouse->id]);
        InboundTaskManualItem::factory()->create(['warehouse_id' => null]);
        Sanctum::actingAs($this->userWithPermissions(['inbound.task.view'], [$firstWarehouse->id]));

        $this->getJson('/api/v1/inbound-tasks/manual-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $firstItem->id)
            ->assertJsonPath('data.0.warehouse_id', $firstWarehouse->id);

        Sanctum::actingAs($this->userWithPermissions(['inbound.task.view'], []));

        $this->getJson('/api/v1/inbound-tasks/manual-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/inbound-tasks/manual-queue?warehouse_id='.$firstWarehouse->id)
            ->assertForbidden();

        Sanctum::actingAs($this->superAdmin());

        $this->getJson('/api/v1/inbound-tasks/manual-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);
    }

    public function test_voiding_source_document_cancels_outstanding_task_and_preserves_completed_quantity(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->publishInboundTaskRule();
        $line = $this->approvedInboundLine($warehouse, $item, $lot, $location, '10.000');
        $document = Document::query()->findOrFail($line->document_id);
        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10.000');
        $supervisor = $this->userWithPermissions(
            [
                'inbound.task.create',
                'inbound.task.view',
                'inbound.task.assign',
                'inbound.task.execute',
                'inbound.order.void',
            ],
            [$warehouse->id],
        );
        Sanctum::actingAs($supervisor);
        $taskId = $this->postJson('/api/v1/inbound-tasks/aggregate', ['warehouse_id' => $warehouse->id])
            ->assertCreated()
            ->json('data.tasks.0.id');
        $this->postJson("/api/v1/inbound-tasks/{$taskId}/assign", ['user_id' => $supervisor->id])
            ->assertOk();
        $this->postJson("/api/v1/inbound-tasks/{$taskId}/progress", [
            'quantity' => '4',
            'idempotency_key' => 'void-progress-1',
        ])->assertOk()->assertJsonPath('data.task.status', 'partially_completed');

        $this->postJson("/api/v1/documents/{$document->id}/void")->assertOk();

        $task = InboundTask::query()->with('sources')->findOrFail($taskId);
        $this->assertSame('cancelled', $task->status->value);
        $this->assertSame('4.000', $task->completed_quantity);
        $this->assertSame('6.000', $task->cancelled_quantity);
        $this->assertSame('0.000', $task->remaining_quantity);
        $source = $task->sources->first();
        $this->assertNotNull($source);
        $this->assertSame('10.000', $source->planned_quantity);
        $this->assertSame('4.000', $source->completed_quantity);
        $this->assertSame('6.000', $source->cancelled_quantity);
        $this->assertSame('0.000', $source->remaining_quantity);
        $this->assertSame('0.000', app(StockService::class)->balanceOf($warehouse->id, $location->id, $item->id, $lot->id));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $supervisor->id,
            'action' => 'inbound.task.cancel',
            'target_type' => 'inbound_task',
            'target_id' => $taskId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.inbound.void',
            'target_type' => 'document',
            'target_id' => $document->id,
        ]);
    }
}
