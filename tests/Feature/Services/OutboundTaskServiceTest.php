<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use App\Services\DocumentService;
use App\Services\OutboundTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundTaskServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_creates_tasks_from_active_reservations_idempotently_and_requires_reservation(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse);
        $first = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $actor, [], 'res-key-1');
        $second = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '4.000', $actor, [], 'res-key-2');
        $service = app(OutboundTaskService::class);

        $task = $service->createFromDocumentLine($actor, $first['line']->id, 2, 'task-key-1');

        $this->assertSame('5.000', $task->planned_quantity);
        $this->assertSame(2, $task->priority);
        $this->assertSame('pending', $task->status->value);
        $this->assertSame($first['reservation']->id, $task->stock_reservation_id);
        $this->assertSame($first['document']->id, $task->document_id);
        $this->assertSame($first['line']->id, $task->document_line_id);
        $this->assertSame($warehouse->id, $task->warehouse_id);
        $this->assertDatabaseCount('outbound_tasks', 1);

        $replayed = $service->createFromDocumentLine($actor, $first['line']->id, 2, 'task-key-1');
        $naturalReplay = $service->createFromDocumentLine($actor, $first['line']->id, 2, 'task-key-other');
        $this->assertSame($task->id, $replayed->id);
        $this->assertSame($task->id, $naturalReplay->id);
        $this->assertDatabaseCount('outbound_tasks', 1);

        try {
            $service->createFromDocumentLine($actor, $second['line']->id, 2, 'task-key-1');
            $this->fail('相同幂等键用于不同出库任务请求应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('幂等键', $exception->getMessage());
        }

        $generated = $service->generateFromReservations($actor, $warehouse->id);
        $this->assertCount(1, $generated['tasks']);
        $this->assertSame('4.000', $generated['tasks']->first()->planned_quantity);
        $this->assertSame(0, $generated['skipped']);

        $again = $service->generateFromReservations($actor, $warehouse->id);
        $this->assertCount(0, $again['tasks']);
        $this->assertDatabaseCount('outbound_tasks', 2);

        $unreservedDocument = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $unreservedLine = DocumentLine::factory()->for($unreservedDocument)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '3.000',
        ]);

        try {
            $service->createFromDocumentLine($actor, $unreservedLine->id, 1, 'task-without-reservation');
            $this->fail('没有有效预占的出库单明细不能创建任务');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('没有有效预占', $exception->getMessage());
        }

        $this->assertDatabaseCount('outbound_tasks', 2);
        $this->assertDatabaseMissing('outbound_tasks', ['document_line_id' => $unreservedLine->id]);
    }

    public function test_editing_draft_document_after_task_creation_cancels_task_without_foreign_key_error(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse);
        $payload = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $actor, [], 'edit-res-1');
        $task = app(OutboundTaskService::class)->createFromDocumentLine($actor, $payload['line']->id);
        $document = $payload['document']->fresh();

        $updated = app(DocumentService::class)->update($actor, $document, [
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'partner_id' => null,
            'remark' => '编辑单据',
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $location->id,
                'quantity' => '5.000',
            ]],
        ]);

        $task->refresh();
        $this->assertSame('cancelled', $task->status->value);
        $this->assertNull($task->document_line_id);
        $this->assertSame($document->id, $task->document_id);
        $this->assertSame($document->id, $updated->id);
        $this->assertSame('released', $payload['reservation']->fresh()->status);
        $this->assertDatabaseHas('document_lines', [
            'document_id' => $document->id,
            'quantity' => '5.000',
        ]);
    }
}
