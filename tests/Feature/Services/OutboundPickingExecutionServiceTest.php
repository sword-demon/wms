<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\OutboundTaskManualItem;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\StockTransaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentService;
use App\Services\OutboundPickingExecutionService;
use App\Services\OutboundTaskService;
use App\Services\OutboundWaveService;
use App\Services\StockReservationService;
use App\Services\StockService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundPickingExecutionServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_claim_pick_partial_and_short_pick_update_quantities_reservation_and_events(): void
    {
        $setup = $this->releasedTask('10.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $task = $setup['task'];

        $claimed = $execution->claim($picker, $task);

        $this->assertSame('in_progress', $claimed->status->value);
        $this->assertSame($picker->id, $claimed->claimed_by);
        $this->assertNotNull($claimed->claimed_at);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'claimed')
            ->count());

        $replayedClaim = $execution->claim($picker, $claimed);
        $this->assertSame('in_progress', $replayedClaim->status->value);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'claimed')
            ->count());

        try {
            $execution->claim($setup['otherPicker'], $claimed);
            $this->fail('已被其他操作员领取的任务不能重复领取');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('已被其他操作员领取', $exception->getMessage());
        }

        $partial = $execution->recordPick($picker, $claimed, '4.000', 'pick-key-1');

        $this->assertSame('partially_picked', $partial->status->value);
        $this->assertSame('4.000', $partial->picked_quantity);
        $this->assertSame('6.000', $partial->remaining_quantity);
        $this->assertSame('0.000', $partial->short_quantity);

        $replayedPick = $execution->recordPick($picker, $partial, '4.000', 'pick-key-1');
        $this->assertSame('4.000', $replayedPick->picked_quantity);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'pick_recorded')
            ->count());

        try {
            $execution->recordPick($picker, $replayedPick, '7.000', 'pick-over');
            $this->fail('实际拣货数量不能超过分配量');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不能超过分配量', $exception->getMessage());
        }

        $short = $execution->reportShort($picker, $replayedPick, '库存不足', 'short-key-1');

        $this->assertSame('pending_review', $short->status->value);
        $this->assertSame('4.000', $short->picked_quantity);
        $this->assertSame('6.000', $short->short_quantity);
        $this->assertSame('0.000', $short->remaining_quantity);
        $this->assertSame('库存不足', $short->short_reason);
        $reservation = $setup['reservation']->fresh();
        $this->assertSame('4.000', $reservation->quantity);
        $this->assertSame('active', $reservation->status);

        $replayedShort = $execution->reportShort($picker, $short, '库存不足', 'short-key-1');
        $this->assertSame('6.000', $replayedShort->short_quantity);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'short_reported')
            ->count());
        $eventTypes = OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->orderBy('id')
            ->pluck('event_type')
            ->all();
        $this->assertSame(['waved', 'released', 'claimed', 'pick_recorded', 'short_reported'], $eventTypes);
        $this->assertSame(
            [$setup['admin']->id, $setup['admin']->id, $picker->id, $picker->id, $picker->id],
            OutboundTaskEvent::query()
                ->where('outbound_task_id', $task->id)
                ->orderBy('id')
                ->pluck('actor_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
        );
        $this->assertNotNull(OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->orderBy('id')
            ->first()
            ?->created_at);
        $this->assertSame($setup['document']->id, $task->document_id);
        $this->assertSame($setup['line']->id, $task->document_line_id);
        $this->assertSame($setup['reservation']->id, $task->stock_reservation_id);
    }

    public function test_review_verifies_picked_against_document_and_ship_consumes_reservation_once(): void
    {
        $setup = $this->releasedTask('5.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $task = $execution->claim($picker, $setup['task']);
        $task = $execution->recordPick($picker, $task, '5.000', 'pick-full-1');
        $this->assertSame('pending_review', $task->status->value);
        $this->assertSame('0.000', $task->remaining_quantity);

        $reviewed = $execution->review($reviewer, $task);

        $this->assertSame('reviewed', $reviewed->status->value);
        $this->assertSame($reviewer->id, $reviewed->reviewed_by);
        $this->assertNotNull($reviewed->reviewed_at);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'review_passed')
            ->count());
        $this->assertSame($reviewer->id, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'review_passed')
            ->value('actor_id'));
        $replayedReview = $execution->review($reviewer, $reviewed);
        $this->assertSame('reviewed', $replayedReview->status->value);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'review_passed')
            ->count());

        $shipped = $execution->ship($reviewer, $reviewed);

        $this->assertSame('completed', $shipped->status->value);
        $this->assertSame($reviewer->id, $shipped->shipped_by);
        $this->assertNotNull($shipped->shipped_at);
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame($reviewer->id, $setup['document']->fresh()->approved_by);
        $this->assertSame('consumed', $setup['reservation']->fresh()->status);
        $this->assertSame('0.000', app(StockService::class)->balanceOf(
            $setup['warehouse']->id,
            $setup['location']->id,
            $setup['item']->id,
            $setup['lot']->id,
        ));
        $this->assertSame(1, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'shipped')
            ->count());
        $shippedAt = $shipped->shipped_at?->toIso8601String();

        $replayedShip = $execution->ship($reviewer, $shipped);

        $this->assertSame('completed', $replayedShip->status->value);
        $this->assertSame($shippedAt, $replayedShip->shipped_at?->toIso8601String());
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame(1, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'shipped')
            ->count());
    }

    public function test_failed_shipping_marks_exception_and_manual_queue_and_retry_recovers(): void
    {
        $setup = $this->releasedTask('5.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $task = $execution->claim($picker, $setup['task']);
        $task = $execution->recordPick($picker, $task, '5.000', 'pick-fail-1');
        $reviewed = $execution->review($reviewer, $task);
        StockBalance::query()
            ->where('warehouse_id', $setup['warehouse']->id)
            ->where('location_id', $setup['location']->id)
            ->where('item_id', $setup['item']->id)
            ->where('lot_id', $setup['lot']->id)
            ->update(['quantity' => '1.000']);

        try {
            $execution->ship($reviewer, $reviewed);
            $this->fail('库存不足时发货应当失败');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('库存不足', $exception->getMessage());
        }

        $failed = $task->fresh();
        $this->assertSame('exception', $failed->status->value);
        $this->assertNotNull($failed->exception_reason);
        $this->assertSame($reviewer->id, $failed->reviewed_by);
        $this->assertNull($failed->shipped_at);
        $this->assertSame('draft', $setup['document']->fresh()->status->value);
        $this->assertSame(0, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
        $this->assertSame('active', $setup['reservation']->fresh()->status);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'exception_marked')
            ->count());
        $this->assertSame($reviewer->id, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'exception_marked')
            ->value('actor_id'));
        $manual = OutboundTaskManualItem::query()->firstOrFail();
        $this->assertSame('ship_outbound_task', $manual->command);
        $this->assertSame('open', $manual->status);
        $this->assertSame($task->id, $manual->outbound_task_id);
        $this->assertSame($setup['warehouse']->id, $manual->warehouse_id);
        $this->assertStringContainsString('库存不足', $manual->error);
        $this->assertGreaterThanOrEqual(1, $manual->attempts);

        StockBalance::query()
            ->where('warehouse_id', $setup['warehouse']->id)
            ->where('location_id', $setup['location']->id)
            ->where('item_id', $setup['item']->id)
            ->where('lot_id', $setup['lot']->id)
            ->update(['quantity' => '5.000']);

        $recovered = $execution->ship($reviewer, $failed);

        $this->assertSame('completed', $recovered->status->value);
        $this->assertNull($recovered->exception_reason);
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame('consumed', $setup['reservation']->fresh()->status);
        $this->assertSame(1, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
        $this->assertSame('resolved', $manual->fresh()->status);
        $this->assertSame($reviewer->id, $manual->fresh()->resolved_by);
        $this->assertNotNull($manual->fresh()->resolved_at);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'shipped')
            ->count());
    }

    public function test_cancel_after_partial_pick_releases_reservation_and_keeps_history_idempotently(): void
    {
        $setup = $this->releasedTask('10.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $task = $execution->claim($picker, $setup['task']);
        $task = $execution->recordPick($picker, $task, '4.000', 'pick-before-cancel');
        $cancelled = $execution->cancel($picker, $task, '现场任务取消');

        $this->assertSame('cancelled', $cancelled->status->value);
        $this->assertSame('4.000', $cancelled->picked_quantity);
        $this->assertSame('6.000', $cancelled->cancelled_quantity);
        $this->assertSame('0.000', $cancelled->remaining_quantity);
        $this->assertSame($picker->id, $cancelled->cancelled_by);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame('现场任务取消', $cancelled->cancel_reason);
        $this->assertSame('released', $setup['reservation']->fresh()->status);
        $this->assertNotNull($setup['reservation']->fresh()->resolved_at);
        $this->assertSame('10.000', app(StockService::class)->balanceOf(
            $setup['warehouse']->id,
            $setup['location']->id,
            $setup['item']->id,
            $setup['lot']->id,
        ));
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'cancelled')
            ->count());
        $cancelledEvent = OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'cancelled')
            ->firstOrFail();
        $this->assertSame('6.000', $cancelledEvent->quantity);
        $this->assertSame($picker->id, $cancelledEvent->actor_id);

        $replayed = $execution->cancel($picker, $cancelled, '现场任务取消');
        $this->assertSame('cancelled', $replayed->status->value);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'cancelled')
            ->count());
        $this->assertSame('released', $setup['reservation']->fresh()->status);
    }

    public function test_review_rejects_short_or_mismatched_picking_and_unreviewed_shipping(): void
    {
        $setup = $this->releasedTask('10.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $task = $execution->claim($picker, $setup['task']);
        $task = $execution->recordPick($picker, $task, '4.000', 'pick-short-review');
        $short = $execution->reportShort($picker, $task, '库存不足', 'short-review');

        try {
            $execution->review($reviewer, $short);
            $this->fail('短拣后实际数量与出库明细不一致，复核应失败');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不能复核通过', $exception->getMessage());
        }

        $this->assertSame('pending_review', $short->fresh()->status->value);
        $this->assertSame('draft', $setup['document']->fresh()->status->value);
        $this->assertSame('active', $setup['reservation']->fresh()->status);
        try {
            $execution->ship($reviewer, $short->fresh());
            $this->fail('未复核/短拣任务不能发货');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('未完成复核', $exception->getMessage());
        }
        $this->assertSame('pending_review', $short->fresh()->status->value);
        $this->assertSame(0, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
    }

    public function test_unreviewed_mismatched_picking_and_missing_permissions_block_shipping(): void
    {
        $setup = $this->releasedTask('5.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $task = $execution->claim($picker, $setup['task']);
        $task = $execution->recordPick($picker, $task, '5.000', 'pick-mismatch');

        try {
            $execution->ship($reviewer, $task);
            $this->fail('未复核任务不能发货');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('未完成复核', $exception->getMessage());
        }

        $this->assertSame('pending_review', $task->fresh()->status->value);
        $this->assertSame('draft', $setup['document']->fresh()->status->value);
        $this->assertSame(0, StockTransaction::query()
            ->where('document_id', $setup['document']->id)
            ->count());
        $viewer = $this->userWithPermissions(['outbound.task.view'], [$setup['warehouse']->id]);

        try {
            $execution->review($picker, $task);
            $this->fail('没有复核权限不能复核');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame('pending_review', $task->fresh()->status->value);

        try {
            $execution->ship($viewer, $task);
            $this->fail('没有发货权限不能发货');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $setup['line']->update(['quantity' => '4.000']);

        try {
            $execution->review($reviewer, $task);
            $this->fail('实际拣货与出库单明细不一致时不能复核通过');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不一致', $exception->getMessage());
        }

        $this->assertSame('pending_review', $task->fresh()->status->value);
        $setup['line']->update(['quantity' => '5.000']);
        $reviewed = $execution->review($reviewer, $task);
        $this->assertSame('reviewed', $reviewed->status->value);

        try {
            $execution->ship($viewer, $reviewed);
            $this->fail('没有发货权限不能发货');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }

        $this->assertSame('reviewed', $reviewed->fresh()->status->value);
    }

    public function test_direct_document_approval_is_blocked_while_outbound_task_is_open(): void
    {
        $setup = $this->releasedOutboundTask('5.000');

        try {
            app(DocumentService::class)->approve($setup['admin'], $setup['document']->fresh());
            $this->fail('存在开放出库任务时不能直接审核出库单');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('出库任务', $exception->getMessage());
        }

        $this->assertSame('draft', $setup['document']->fresh()->status->value);
        $this->assertSame('active', $setup['reservation']->fresh()->status);
        $this->assertSame('released', $setup['task']->fresh()->status->value);
        $this->assertSame(0, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
    }

    public function test_stale_pending_task_with_expired_reservation_can_be_cancelled(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $admin = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $admin);
        $payload = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $admin);
        $task = app(OutboundTaskService::class)->createFromDocumentLine($admin, $payload['line']->id);
        $payload['reservation']->update(['expires_at' => now()->subMinute()]);
        $canceller = $this->userWithPermissions(
            ['outbound.picking.cancel', 'outbound.task.view'],
            [$warehouse->id],
        );

        $cancelled = app(OutboundPickingExecutionService::class)->cancel($canceller, $task, '过期任务清理');

        $this->assertSame('cancelled', $cancelled->status->value);
        $this->assertSame('5.000', $cancelled->cancelled_quantity);
        $this->assertSame('0.000', $cancelled->remaining_quantity);
        $this->assertSame($canceller->id, $cancelled->cancelled_by);
        $this->assertSame('过期任务清理', $cancelled->cancel_reason);
        $this->assertSame('released', $payload['reservation']->fresh()->status);
        $this->assertSame(1, OutboundTaskEvent::query()
            ->where('outbound_task_id', $task->id)
            ->where('event_type', 'cancelled')
            ->count());
    }

    public function test_short_pick_creates_manual_item_and_can_resume_and_complete(): void
    {
        $setup = $this->releasedTask('10.000');
        $execution = app(OutboundPickingExecutionService::class);
        $picker = $setup['picker'];
        $reviewer = $setup['reviewer'];
        $task = $execution->claim($picker, $setup['task']);
        $task = $execution->recordPick($picker, $task, '4.000', 'pick-short-resume');
        $short = $execution->reportShort($picker, $task, '库存不足', 'short-resume-1');
        $manual = OutboundTaskManualItem::query()->firstOrFail();
        $this->assertSame('short_pick_outbound_task', $manual->command);
        $this->assertSame('open', $manual->status);
        $this->assertSame($task->id, $manual->outbound_task_id);

        $resumed = $execution->resumePick($picker, $short);

        $this->assertSame('partially_picked', $resumed->status->value);
        $this->assertSame('0.000', $resumed->short_quantity);
        $this->assertSame('6.000', $resumed->remaining_quantity);
        $this->assertNull($resumed->short_reason);
        $this->assertSame('10.000', $setup['reservation']->fresh()->quantity);
        $this->assertSame('resolved', $manual->fresh()->status);
        $this->assertSame($picker->id, $manual->fresh()->resolved_by);

        $completedPick = $execution->recordPick($picker, $resumed, '6.000', 'pick-short-resume-2');
        $this->assertSame('pending_review', $completedPick->status->value);
        $reviewed = $execution->review($reviewer, $completedPick);
        $shipped = $execution->ship($reviewer, $reviewed);
        $this->assertSame('completed', $shipped->status->value);
        $this->assertSame('approved', $setup['document']->fresh()->status->value);
        $this->assertSame(1, StockTransaction::query()->where('document_id', $setup['document']->id)->count());
    }

    public function test_incomplete_other_task_does_not_mark_reviewed_task_exception(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item1 = Item::factory()->create();
        $lot1 = Lot::factory()->for($item1)->create();
        $item2 = Item::factory()->create();
        $lot2 = Lot::factory()->for($item2)->create();
        $admin = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $admin);
        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $line1 = DocumentLine::factory()->for($document)->create([
            'item_id' => $item1->id,
            'lot_id' => $lot1->id,
            'location_id' => $location->id,
            'quantity' => '5.000',
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item1->id, $lot1->id, '5.000');
        app(StockReservationService::class)->create($admin, $line1->id, '5.000', 'multi-res-1');
        $line2 = DocumentLine::factory()->for($document)->create([
            'item_id' => $item2->id,
            'lot_id' => $lot2->id,
            'location_id' => $location->id,
            'quantity' => '3.000',
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item2->id, $lot2->id, '3.000');
        app(StockReservationService::class)->create($admin, $line2->id, '3.000', 'multi-res-2');
        $taskService = app(OutboundTaskService::class);
        $task1 = $taskService->createFromDocumentLine($admin, $line1->id);
        $taskService->createFromDocumentLine($admin, $line2->id);
        $wave = app(OutboundWaveService::class)->create($admin, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'multi-line-wave',
        ]);
        app(OutboundWaveService::class)->release($admin, $wave);
        $picker = $this->userWithPermissions(
            ['outbound.picking.claim', 'outbound.picking.execute'],
            [$warehouse->id],
        );
        $reviewer = $this->userWithPermissions(
            ['outbound.picking.review', 'outbound.picking.ship', 'outbound.picking.manage'],
            [$warehouse->id],
        );
        $execution = app(OutboundPickingExecutionService::class);
        $task1 = $execution->claim($picker, $task1->fresh());
        $task1 = $execution->recordPick($picker, $task1, '5.000', 'multi-pick-1');
        $task1 = $execution->review($reviewer, $task1);

        try {
            $execution->ship($reviewer, $task1);
            $this->fail('另一条明细未完成复核时不能发货');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不能发货', $exception->getMessage());
        }

        $fresh = $task1->fresh();
        $this->assertSame('reviewed', $fresh->status->value);
        $this->assertNull($fresh->exception_reason);
        $this->assertDatabaseCount('outbound_task_manual_items', 0);
        $this->assertSame('draft', $document->fresh()->status->value);
        $this->assertSame(0, StockTransaction::query()->where('document_id', $document->id)->count());
    }

    /**
     * @return array{
     *     task: OutboundTask,
     *     document: Document,
     *     line: DocumentLine,
     *     reservation: StockReservation,
     *     picker: User,
     *     otherPicker: User,
     *     reviewer: User,
     *     admin: User,
     *     warehouse: Warehouse,
     *     location: Location,
     *     item: Item,
     *     lot: Lot
     * }
     */
    private function releasedTask(string $quantity): array
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $admin = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $admin);
        $payload = $this->reservedOutboundLine($warehouse, $item, $lot, $location, $quantity, $admin);
        $task = app(OutboundTaskService::class)->createFromDocumentLine($admin, $payload['line']->id);
        $wave = app(OutboundWaveService::class)->create($admin, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'execution-wave-'.Str::uuid()->toString(),
        ]);
        app(OutboundWaveService::class)->release($admin, $wave);
        $picker = $this->userWithPermissions(
            ['outbound.picking.claim', 'outbound.picking.execute', 'outbound.picking.cancel'],
            [$warehouse->id],
        );
        $otherPicker = $this->userWithPermissions(
            ['outbound.picking.claim', 'outbound.picking.execute', 'outbound.picking.cancel'],
            [$warehouse->id],
        );
        $reviewer = $this->userWithPermissions(
            ['outbound.picking.review', 'outbound.picking.ship', 'outbound.task.view'],
            [$warehouse->id],
        );

        return [
            'task' => $task->fresh(),
            'document' => $payload['document']->fresh(),
            'line' => $payload['line']->fresh(),
            'reservation' => $payload['reservation']->fresh(),
            'picker' => $picker,
            'otherPicker' => $otherPicker,
            'reviewer' => $reviewer,
            'admin' => $admin,
            'warehouse' => $warehouse,
            'location' => $location,
            'item' => $item,
            'lot' => $lot,
        ];
    }
}
