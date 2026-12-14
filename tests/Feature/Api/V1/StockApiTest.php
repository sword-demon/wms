<?php

namespace Tests\Feature\Api\V1;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class StockApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_lists_balances_only_for_authorized_warehouses(): void
    {
        $allowed = Warehouse::factory()->create();
        $other = Warehouse::factory()->create();
        $this->stock($allowed, '10');
        $this->stock($other, '5');

        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view'], [$allowed->id]));

        $response = $this->getJson('/api/v1/stock/balances')->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame($allowed->id, $response->json('data.0.warehouse_id'));
        $this->assertSame('10.000', $response->json('data.0.quantity'));
    }

    public function test_hides_zero_balances_by_default(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        StockBalance::factory()->create([
            'warehouse_id' => $warehouse->id,
            'location_id' => $location->id,
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'quantity' => '0',
        ]);

        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view'], [$warehouse->id]));

        $this->getJson('/api/v1/stock/balances')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/stock/balances?hide_zero=0')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_opening_import_creates_an_approved_opening_document_and_stock(): void
    {
        $warehouse = Warehouse::factory()->create(['code' => 'WH-01']);
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01-01']);
        $item = Item::factory()->create(['sku' => 'SKU-1']);

        Sanctum::actingAs($this->userWithPermissions(['stock.opening.import'], [$warehouse->id]));

        $response = $this->postJson('/api/v1/stock/opening-import', [
            'rows' => [
                ['warehouse_code' => 'WH-01', 'location_code' => 'A-01-01', 'item_sku' => 'SKU-1', 'lot_no' => 'LOT-1', 'quantity' => '25.5'],
            ],
        ])->assertCreated();

        $this->assertSame('approved', $response->json('data.documents.0.status'));
        $this->assertTrue($response->json('data.documents.0.is_opening'));
        $this->assertSame('other_inbound', $response->json('data.documents.0.biz_type'));
        $this->assertDatabaseHas('stock_balances', [
            'warehouse_id' => $warehouse->id,
            'location_id' => $location->id,
            'item_id' => $item->id,
            'quantity' => '25.5',
        ]);
        $this->assertSame(1, StockTransaction::query()->count());
    }

    public function test_opening_import_rejects_an_unknown_location_with_422_and_imports_nothing(): void
    {
        $warehouse = Warehouse::factory()->create(['code' => 'WH-01']);
        Item::factory()->create(['sku' => 'SKU-1']);

        Sanctum::actingAs($this->userWithPermissions(['stock.opening.import'], [$warehouse->id]));

        $this->postJson('/api/v1/stock/opening-import', [
            'rows' => [
                ['warehouse_code' => 'WH-01', 'location_code' => 'NOPE', 'item_sku' => 'SKU-1', 'lot_no' => 'LOT-1', 'quantity' => '5'],
            ],
        ])->assertStatus(422)->assertJsonPath('errors.rows.0.location_code.0', '库位不存在或不属于该仓库');

        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('stock_balances', 0);
    }

    public function test_opening_import_requires_the_opening_permission(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view']));

        $this->postJson('/api/v1/stock/opening-import', ['rows' => []])->assertForbidden();
    }

    public function test_outbound_suggestions_order_by_expiry_then_inbound_time(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $stock = app(StockService::class);

        $early = Lot::factory()->for($item)->create(['lot_no' => 'EARLY', 'expiry_date' => now()->addDays(10)->toDateString()]);
        $late = Lot::factory()->for($item)->create(['lot_no' => 'LATE', 'expiry_date' => now()->addDays(200)->toDateString()]);
        $noExpiry = Lot::factory()->for($item)->create(['lot_no' => 'NONE', 'expiry_date' => null]);

        $stock->change($warehouse->id, $location->id, $item->id, $late->id, '10');
        $stock->change($warehouse->id, $location->id, $item->id, $noExpiry->id, '10');
        $stock->change($warehouse->id, $location->id, $item->id, $early->id, '10');

        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]));

        $response = $this->getJson("/api/v1/stock/outbound-suggestions?warehouse_id={$warehouse->id}&item_id={$item->id}&quantity=12")
            ->assertOk();

        $this->assertSame(['EARLY', 'LATE', 'NONE'], array_column($response->json('data.rows'), 'lot_no'));
        $this->assertSame('10.000', $response->json('data.rows.0.suggested_quantity'));
        $this->assertSame('2.000', $response->json('data.rows.1.suggested_quantity'));
        $this->assertSame('0.000', $response->json('data.rows.2.suggested_quantity'));
        $this->assertSame('0.000', $response->json('data.shortage'));
    }

    public function test_outbound_suggestions_deduct_active_reservations_and_exclude_disabled_locations(): void
    {
        $warehouse = Warehouse::factory()->create();
        $activeLocation = Location::factory()->for($warehouse)->create(['code' => 'A-01-01']);
        $disabledLocation = Location::factory()->for($warehouse)->create(['code' => 'A-01-02', 'is_active' => false]);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create(['expiry_date' => now()->addDays(10)->toDateString()]);
        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $line = DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $activeLocation->id,
            'quantity' => '7',
        ]);
        $stock = app(StockService::class);
        $stock->change($warehouse->id, $activeLocation->id, $item->id, $lot->id, '10');
        $stock->change($warehouse->id, $disabledLocation->id, $item->id, $lot->id, '20');

        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]));

        $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '7',
            'idempotency_key' => 'reservation-1',
        ])->assertCreated();

        $response = $this->getJson("/api/v1/stock/outbound-suggestions?warehouse_id={$warehouse->id}&item_id={$item->id}")
            ->assertOk();

        $this->assertCount(1, $response->json('data.rows'));
        $this->assertSame('3.000', $response->json('data.rows.0.available_quantity'));
        $this->assertSame($activeLocation->id, $response->json('data.rows.0.location_id'));
    }

    public function test_outbound_suggestion_rejects_a_warehouse_outside_the_users_scope(): void
    {
        $warehouse = Warehouse::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view']));

        $this->getJson("/api/v1/stock/outbound-suggestions?warehouse_id={$warehouse->id}")->assertForbidden();
    }

    public function test_reservation_cannot_exceed_available_quantity_and_same_key_is_idempotent(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $line = DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '6',
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');
        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]));
        $payload = [
            'document_line_id' => $line->id,
            'quantity' => '6',
            'idempotency_key' => 'reservation-idempotent',
        ];

        $first = $this->postJson('/api/v1/stock/reservations', $payload)->assertCreated();
        $second = $this->postJson('/api/v1/stock/reservations', $payload)->assertCreated();

        $this->assertSame($first->json('data.reservation.id'), $second->json('data.reservation.id'));
        $this->assertDatabaseCount('stock_reservations', 1);
        $this->postJson('/api/v1/stock/reservations', [...$payload, 'idempotency_key' => 'reservation-excess', 'quantity' => '5'])
            ->assertUnprocessable();
        $this->assertDatabaseCount('stock_reservations', 1);
    }

    public function test_ledger_lists_transactions_for_authorized_warehouses_only(): void
    {
        $allowed = Warehouse::factory()->create();
        $other = Warehouse::factory()->create();
        $this->stock($allowed, '10');
        $this->stock($other, '10');

        Sanctum::actingAs($this->userWithPermissions(['stock.ledger.view'], [$allowed->id]));

        $response = $this->getJson('/api/v1/stock/ledger')->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame($allowed->id, $response->json('data.0.warehouse_id'));
        $this->assertSame('10.000', $response->json('data.0.quantity_change'));
    }

    private function stock(Warehouse $warehouse, string $quantity): void
    {
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, $quantity);
    }
}
