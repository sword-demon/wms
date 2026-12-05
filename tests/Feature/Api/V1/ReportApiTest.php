<?php

namespace Tests\Feature\Api\V1;

use App\Models\Document;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class ReportApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_balance_report_groups_quantities_by_warehouse_item_and_lot(): void
    {
        $warehouse = Warehouse::factory()->create();
        $first = Location::factory()->for($warehouse)->create();
        $second = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create(['sku' => 'SKU-1']);
        $lot = Lot::factory()->for($item)->create(['lot_no' => 'LOT-1']);
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $first->id, $item->id, $lot->id, '6');
        $stock->change($warehouse->id, $second->id, $item->id, $lot->id, '4');

        Sanctum::actingAs($this->userWithPermissions(['report.balance.view'], [$warehouse->id]));

        $response = $this->getJson('/api/v1/reports/balance')->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame('SKU-1', $response->json('data.0.item_sku'));
        $this->assertSame(2, $response->json('data.0.location_count'));
        $this->assertSame('10.000', $response->json('data.0.quantity'));
    }

    public function test_inbound_report_lists_only_approved_inbound_movements(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $stock = app(StockService::class);

        $approvedDocument = Document::factory()->inbound()->approved()->create(['warehouse_id' => $warehouse->id]);
        $draftDocument = Document::factory()->inbound()->create(['warehouse_id' => $warehouse->id]);

        $stock->change($warehouse->id, $location->id, $item->id, Lot::factory()->for($item)->create()->id, '5', $approvedDocument->id);
        $stock->change($warehouse->id, $location->id, $item->id, Lot::factory()->for($item)->create()->id, '3', $draftDocument->id);

        Sanctum::actingAs($this->userWithPermissions(['report.inbound.view'], [$warehouse->id]));

        $response = $this->getJson('/api/v1/reports/inbound')->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame($approvedDocument->doc_no, $response->json('data.0.doc_no'));
        $this->assertSame('5.000', $response->json('data.0.quantity'));
    }

    public function test_exports_the_balance_report_as_csv(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create(['sku' => 'SKU-1']);
        $lot = Lot::factory()->for($item)->create(['lot_no' => 'LOT-1']);

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '7');

        Sanctum::actingAs($this->userWithPermissions(['report.balance.view'], [$warehouse->id]));

        $response = $this->get('/api/v1/reports/balance?export=csv');

        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();

        $this->assertStringContainsString('仓库编码', $csv);
        $this->assertStringContainsString('SKU-1', $csv);
        $this->assertStringContainsString('LOT-1', $csv);
    }

    public function test_movement_csv_only_has_the_opening_column_for_inbound(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $inbound = Document::factory()->inbound()->approved()->create(['warehouse_id' => $warehouse->id]);
        $outbound = Document::factory()->outbound()->approved()->create(['warehouse_id' => $warehouse->id]);

        $stock->change($warehouse->id, $location->id, $item->id, $lot->id, '5', $inbound->id);
        $stock->change($warehouse->id, $location->id, $item->id, $lot->id, '-2', $outbound->id);

        Sanctum::actingAs($this->userWithPermissions(['report.inbound.view', 'report.outbound.view'], [$warehouse->id]));

        $inboundCsv = $this->get('/api/v1/reports/inbound?export=csv')->assertOk()->streamedContent();
        $outboundCsv = $this->get('/api/v1/reports/outbound?export=csv')->assertOk()->streamedContent();

        $this->assertStringContainsString('期初', $inboundCsv);
        $this->assertStringNotContainsString('期初', $outboundCsv);
        $this->assertStringContainsString('数量', $outboundCsv);
    }

    public function test_stocktake_report_lists_snapshot_counted_and_difference(): void
    {
        $warehouse = Warehouse::factory()->create();
        $first = Location::factory()->for($warehouse)->create();
        $second = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create(['sku' => 'SKU-1']);
        $lot = Lot::factory()->for($item)->create(['lot_no' => 'LOT-1']);
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $first->id, $item->id, $lot->id, '10');
        $stock->change($warehouse->id, $second->id, $item->id, $lot->id, '5');

        Sanctum::actingAs($this->userWithPermissions(
            ['stocktake.order.view', 'stocktake.order.create', 'stocktake.order.update', 'stocktake.order.approve', 'report.stocktake.view'],
            [$warehouse->id],
        ));

        $created = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated();

        $documentId = $created->json('data.document.id');
        $lines = $created->json('data.document.lines');

        $this->putJson("/api/v1/stocktakes/{$documentId}/counts", [
            'counts' => [
                ['line_id' => $lines[0]['id'], 'counted_quantity' => '12'],
                ['line_id' => $lines[1]['id'], 'counted_quantity' => '5'],
            ],
        ])->assertOk();

        $this->postJson("/api/v1/stocktakes/{$documentId}/approve")->assertOk();

        $response = $this->getJson('/api/v1/reports/stocktake')->assertOk();

        $this->assertSame(2, $response->json('meta.total'));

        $differences = array_column($response->json('data'), 'difference');
        sort($differences);
        $this->assertSame(['0.000', '2.000'], $differences);

        $onlyDiff = $this->getJson('/api/v1/reports/stocktake?only_diff=1')->assertOk();
        $this->assertSame(1, $onlyDiff->json('meta.total'));
        $this->assertSame('2.000', $onlyDiff->json('data.0.difference'));

        $csv = $this->get('/api/v1/reports/stocktake?export=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('快照数量', $csv);
        $this->assertStringContainsString('实盘数量', $csv);
    }

    public function test_forbids_the_report_without_its_permission(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view']));

        $this->getJson('/api/v1/reports/balance')->assertForbidden();
    }
}
