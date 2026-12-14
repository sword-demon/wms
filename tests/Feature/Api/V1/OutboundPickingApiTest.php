<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\OutboundTaskManualItem;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundPickingApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_picking_execution_api_flow_records_claim_pick_review_ship_and_audit(): void
    {
        $setup = $this->releasedOutboundTask('5.000');
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $taskId = $setup['task']->id;
        Sanctum::actingAs($picker);

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/claim")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'in_progress')
            ->assertJsonPath('data.task.claimed_by', $picker->id);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $picker->id,
            'action' => 'outbound.task.claim',
            'target_type' => 'outbound_task',
            'target_id' => $taskId,
        ]);

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '2',
            'idempotency_key' => 'api-pick-1',
        ])->assertOk()
            ->assertJsonPath('data.task.status', 'partially_picked')
            ->assertJsonPath('data.task.picked_quantity', '2.000')
            ->assertJsonPath('data.task.remaining_quantity', '3.000');
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '2',
            'idempotency_key' => 'api-pick-1',
        ])->assertOk()->assertJsonPath('data.task.picked_quantity', '2.000');
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $taskId)
            ->where('event_type', 'pick_recorded')
            ->count());

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '3',
            'idempotency_key' => 'api-pick-2',
        ])->assertOk()
            ->assertJsonPath('data.task.status', 'pending_review')
            ->assertJsonPath('data.task.picked_quantity', '5.000')
            ->assertJsonPath('data.task.remaining_quantity', '0.000');
        $this->assertSame(2, AuditLog::query()->where('action', 'outbound.task.pick')->count());

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/review")->assertForbidden();

        Sanctum::actingAs($reviewer);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/review")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'reviewed')
            ->assertJsonPath('data.task.reviewed_by', $reviewer->id);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/review")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'reviewed');
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.task.review')->count());

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/ship")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'completed')
            ->assertJsonPath('data.task.shipped_by', $reviewer->id);
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame('consumed', $setup['reservation']->fresh()->status);
        $this->assertSame(1, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.task.ship')->count());

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/ship")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'completed');
        $this->assertSame(1, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.task.ship')->count());

        $this->getJson("/api/v1/outbound-tasks/{$taskId}")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'completed')
            ->assertJsonPath('data.task.picked_quantity', '5.000')
            ->assertJsonPath('data.task.remaining_quantity', '0.000')
            ->assertJsonPath('data.task.reviewed_by', $reviewer->id)
            ->assertJsonPath('data.task.shipped_by', $reviewer->id)
            ->assertJsonCount(7, 'data.task.events')
            ->assertJsonPath('data.task.events.0.event_type', 'waved')
            ->assertJsonPath('data.task.events.1.event_type', 'released')
            ->assertJsonPath('data.task.events.2.event_type', 'claimed')
            ->assertJsonPath('data.task.events.6.event_type', 'shipped');

        Sanctum::actingAs($this->userWithPermissions(['outbound.task.view'], []));
        $this->getJson("/api/v1/outbound-tasks/{$taskId}")->assertForbidden();
    }

    public function test_short_pick_flow_via_api_validates_reason_and_blocks_review_and_shipping(): void
    {
        $setup = $this->releasedOutboundTask('10.000');
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $taskId = $setup['task']->id;
        Sanctum::actingAs($picker);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/claim")->assertOk();
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '4',
            'idempotency_key' => 'api-short-pick',
        ])->assertOk()->assertJsonPath('data.task.status', 'partially_picked');

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/short-picks", [
            'idempotency_key' => 'api-short-1',
        ])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/short-picks", [
            'reason' => '库存不足',
            'idempotency_key' => 'api-short-1',
        ])->assertOk()
            ->assertJsonPath('data.task.status', 'pending_review')
            ->assertJsonPath('data.task.picked_quantity', '4.000')
            ->assertJsonPath('data.task.short_quantity', '6.000')
            ->assertJsonPath('data.task.remaining_quantity', '0.000')
            ->assertJsonPath('data.task.short_reason', '库存不足');
        $this->assertSame('4.000', $setup['reservation']->fresh()->quantity);
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.task.short')->count());

        Sanctum::actingAs($reviewer);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/review")
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '不能复核通过'));
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/ship")
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '未完成复核'));
        $this->assertSame('pending_review', OutboundTask::query()->findOrFail($taskId)->status->value);
        $this->assertSame(0, StockTransaction::query()->where('document_id', $setup['document']->id)->count());

        Sanctum::actingAs($picker);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/cancel", ['reason' => '短拣取消'])
            ->assertOk()
            ->assertJsonPath('data.task.status', 'cancelled')
            ->assertJsonPath('data.task.picked_quantity', '4.000')
            ->assertJsonPath('data.task.short_quantity', '6.000');
        $this->assertSame('released', $setup['reservation']->fresh()->status);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/cancel", ['reason' => '短拣取消'])
            ->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.task.cancel')->count());
    }

    public function test_failed_shipping_api_marks_exception_and_manual_queue_resolve(): void
    {
        $setup = $this->reviewedOutboundTask('5.000');
        $reviewer = $setup['reviewer'];
        $taskId = $setup['task']->id;
        StockBalance::query()
            ->where('warehouse_id', $setup['warehouse']->id)
            ->where('location_id', $setup['location']->id)
            ->where('item_id', $setup['item']->id)
            ->where('lot_id', $setup['lot']->id)
            ->update(['quantity' => '1.000']);

        Sanctum::actingAs($reviewer);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/ship")
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '库存不足'));
        $failed = OutboundTask::query()->findOrFail($taskId);
        $this->assertSame('exception', $failed->status->value);
        $this->assertNotNull($failed->exception_reason);
        $this->assertSame(0, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
        $this->assertSame('active', $setup['reservation']->fresh()->status);

        $otherWarehouse = Warehouse::factory()->create();
        OutboundTaskManualItem::factory()->create(['warehouse_id' => $otherWarehouse->id]);
        $this->getJson('/api/v1/outbound-tasks/manual-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.outbound_task_id', $taskId)
            ->assertJsonPath('data.0.status', 'open')
            ->assertJsonPath('data.0.command', 'ship_outbound_task');
        $manual = OutboundTaskManualItem::query()->where('outbound_task_id', $taskId)->firstOrFail();

        $this->postJson("/api/v1/outbound-tasks/manual-queue/{$manual->id}/resolve", [
            'note' => '已人工核查库存',
        ])->assertOk()
            ->assertJsonPath('data.item.status', 'resolved')
            ->assertJsonPath('data.item.resolution_note', '已人工核查库存')
            ->assertJsonPath('data.item.resolved_by', $reviewer->id);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $reviewer->id,
            'action' => 'outbound.task.resolve',
            'target_type' => 'outbound_task_manual_item',
            'target_id' => $manual->id,
        ]);

        StockBalance::query()
            ->where('warehouse_id', $setup['warehouse']->id)
            ->where('location_id', $setup['location']->id)
            ->where('item_id', $setup['item']->id)
            ->where('lot_id', $setup['lot']->id)
            ->update(['quantity' => '5.000']);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/ship")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'completed');
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame(1, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
        $this->assertSame('resolved', $manual->fresh()->status);

        Sanctum::actingAs($this->userWithPermissions(['outbound.picking.manage'], []));
        $this->getJson('/api/v1/outbound-tasks/manual-queue')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->postJson("/api/v1/outbound-tasks/manual-queue/{$manual->id}/resolve")->assertForbidden();
    }

    public function test_picking_api_enforces_warehouse_access_for_claim_and_pick(): void
    {
        $setup = $this->releasedOutboundTask('5.000');
        $taskId = $setup['task']->id;
        $outsider = $this->userWithPermissions(
            ['outbound.picking.claim', 'outbound.picking.execute', 'outbound.task.view'],
            [],
        );
        Sanctum::actingAs($outsider);

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/claim")->assertForbidden();
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '1',
            'idempotency_key' => 'outsider-pick',
        ])->assertForbidden();
        $this->assertSame('released', $setup['task']->fresh()->status->value);

        Sanctum::actingAs($setup['picker']);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/claim")->assertOk();
        $viewer = $this->userWithPermissions(['outbound.task.view'], [$setup['warehouse']->id]);
        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '1',
            'idempotency_key' => 'viewer-pick',
        ])->assertForbidden();
        $this->assertSame('in_progress', $setup['task']->fresh()->status->value);
    }

    public function test_short_pick_resume_endpoint_restores_reservation_and_allows_completion(): void
    {
        $setup = $this->releasedOutboundTask('10.000');
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $taskId = $setup['task']->id;
        Sanctum::actingAs($picker);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/claim")->assertOk();
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '4',
            'idempotency_key' => 'api-resume-pick-1',
        ])->assertOk();
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/short-picks", [
            'reason' => '临时缺货',
            'idempotency_key' => 'api-resume-short-1',
        ])->assertOk()->assertJsonPath('data.task.status', 'pending_review');
        $this->assertDatabaseHas('outbound_task_manual_items', [
            'outbound_task_id' => $taskId,
            'command' => 'short_pick_outbound_task',
            'status' => 'open',
        ]);

        $this->postJson("/api/v1/outbound-tasks/{$taskId}/resume-pick")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'partially_picked')
            ->assertJsonPath('data.task.short_quantity', '0.000')
            ->assertJsonPath('data.task.remaining_quantity', '6.000');
        $this->assertSame('10.000', $setup['reservation']->fresh()->quantity);
        $this->assertDatabaseHas('outbound_task_manual_items', [
            'outbound_task_id' => $taskId,
            'command' => 'short_pick_outbound_task',
            'status' => 'resolved',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $picker->id,
            'action' => 'outbound.task.resume_pick',
        ]);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/picks", [
            'quantity' => '6',
            'idempotency_key' => 'api-resume-pick-2',
        ])->assertOk()->assertJsonPath('data.task.status', 'pending_review');

        Sanctum::actingAs($reviewer);
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/review")->assertOk();
        $this->postJson("/api/v1/outbound-tasks/{$taskId}/ship")
            ->assertOk()
            ->assertJsonPath('data.task.status', 'completed');
        $this->assertSame(1, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
    }
}
