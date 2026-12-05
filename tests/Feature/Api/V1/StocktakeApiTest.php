<?php

namespace Tests\Feature\Api\V1;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\StockService;
use App\Support\SystemParams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class StocktakeApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    /**
     * @var list<string>
     */
    private const PERMISSIONS = [
        'stocktake.order.view',
        'stocktake.order.create',
        'stocktake.order.update',
        'stocktake.order.approve',
        'stocktake.order.void',
    ];

    public function test_creates_a_stocktake_with_a_snapshot_of_the_whole_warehouse(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $response = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
            'remark' => '月末全盘',
        ])->assertCreated()
            ->assertJsonPath('data.document.doc_type', 'stocktake')
            ->assertJsonPath('data.document.status', 'draft')
            ->assertJsonPath('data.document.scope_type', 'warehouse')
            ->assertJsonPath('data.document.lines.0.snapshot_quantity', '10.000');

        $this->assertStringStartsWith('PD', $response->json('data.document.doc_no'));
        $this->assertNull($response->json('data.document.lines.0.counted_quantity'));
    }

    public function test_zone_scope_only_snapshots_balances_in_the_selected_zones(): void
    {
        $warehouse = Warehouse::factory()->create();
        $zone = Zone::factory()->for($warehouse)->create();
        $inZone = Location::factory()->for($warehouse)->create(['zone_id' => $zone->id]);
        $otherZone = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $inZone->id, $item->id, $lot->id, '4');
        $stock->change($warehouse->id, $otherZone->id, $item->id, $lot->id, '9');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $response = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'zone',
            'zone_ids' => [$zone->id],
        ])->assertCreated();

        $this->assertSame(1, count($response->json('data.document.lines')));
        $this->assertSame($inZone->id, $response->json('data.document.lines.0.location_id'));
    }

    public function test_moved_scope_only_snapshots_balances_changed_inside_the_period(): void
    {
        $warehouse = Warehouse::factory()->create();
        $first = Location::factory()->for($warehouse)->create();
        $second = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $old = $stock->change($warehouse->id, $first->id, $item->id, $lot->id, '5');
        $stock->change($warehouse->id, $second->id, $item->id, $lot->id, '3');

        DB::table('stock_transactions')->where('id', $old->id)->update(['created_at' => now()->subDays(3)]);

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $response = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'moved',
            'moved_from' => now()->subDay()->toDateTimeString(),
            'moved_to' => now()->addDay()->toDateTimeString(),
        ])->assertCreated();

        $this->assertSame(1, count($response->json('data.document.lines')));
        $this->assertSame($second->id, $response->json('data.document.lines.0.location_id'));
    }

    public function test_rejects_a_stocktake_when_the_scope_has_no_stock(): void
    {
        $warehouse = Warehouse::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertStatus(422)->assertJsonPath('message', '所选范围内没有库存余额，无法创建盘点单');

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_approving_generates_and_applies_gain_and_loss_documents(): void
    {
        $warehouse = Warehouse::factory()->create();
        $first = Location::factory()->for($warehouse)->create();
        $second = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $first->id, $item->id, $lot->id, '10');
        $stock->change($warehouse->id, $second->id, $item->id, $lot->id, '5');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $created = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated();

        $documentId = $created->json('data.document.id');
        $lines = $created->json('data.document.lines');

        $this->putJson("/api/v1/stocktakes/{$documentId}/counts", [
            'counts' => [
                ['line_id' => $lines[0]['id'], 'counted_quantity' => '12'],
                ['line_id' => $lines[1]['id'], 'counted_quantity' => '3'],
            ],
        ])->assertOk()->assertJsonPath('data.document.status', 'counting');

        $approved = $this->postJson("/api/v1/stocktakes/{$documentId}/approve")
            ->assertOk()
            ->assertJsonPath('data.document.status', 'approved');

        $generated = $approved->json('data.document.generated_documents');
        $this->assertCount(2, $generated);

        $types = array_column($generated, 'doc_type');
        $this->assertContains(DocumentType::Inbound->value, $types);
        $this->assertContains(DocumentType::Outbound->value, $types);

        foreach ($generated as $child) {
            $this->assertSame(DocumentStatus::Approved->value, $child['status']);
        }

        $this->assertDatabaseHas('stock_balances', ['location_id' => $first->id, 'quantity' => '12.000']);
        $this->assertDatabaseHas('stock_balances', ['location_id' => $second->id, 'quantity' => '3.000']);

        $this->assertDatabaseHas('documents', [
            'id' => $documentId,
            'source_document_id' => null,
        ]);
        $this->assertSame(2, DB::table('documents')->where('source_document_id', $documentId)->count());
    }

    public function test_rejects_approval_while_some_lines_are_not_counted(): void
    {
        $warehouse = Warehouse::factory()->create();
        $first = Location::factory()->for($warehouse)->create();
        $second = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $first->id, $item->id, $lot->id, '10');
        $stock->change($warehouse->id, $second->id, $item->id, $lot->id, '5');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $created = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated();

        $documentId = $created->json('data.document.id');
        $lines = $created->json('data.document.lines');

        $this->putJson("/api/v1/stocktakes/{$documentId}/counts", [
            'counts' => [['line_id' => $lines[0]['id'], 'counted_quantity' => '10']],
        ])->assertOk();

        $this->postJson("/api/v1/stocktakes/{$documentId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('message', '还有 1 行未录入实盘数量，无法审核');

        $this->assertSame('counting', Document::query()->findOrFail($documentId)->status->value);
    }

    public function test_rejects_approval_when_stock_was_reduced_after_the_snapshot(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $created = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated();

        $documentId = $created->json('data.document.id');
        $lineId = $created->json('data.document.lines.0.id');

        // 快照之后库存被其它单据扣掉 8，只剩 2；实盘 0 意味着要出库 10，库存不足。
        $stock->change($warehouse->id, $location->id, $item->id, $lot->id, '-8');

        $this->putJson("/api/v1/stocktakes/{$documentId}/counts", [
            'counts' => [['line_id' => $lineId, 'counted_quantity' => '0']],
        ])->assertOk();

        $this->postJson("/api/v1/stocktakes/{$documentId}/approve")
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '盘点审核失败'));

        $this->assertSame('counting', Document::query()->findOrFail($documentId)->status->value);
        $this->assertSame(0, DB::table('documents')->where('source_document_id', $documentId)->count());
        $this->assertDatabaseHas('stock_balances', ['location_id' => $location->id, 'quantity' => '2.000']);
    }

    public function test_rejects_voiding_an_approved_stocktake(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $created = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated();

        $documentId = $created->json('data.document.id');
        $lineId = $created->json('data.document.lines.0.id');

        $this->putJson("/api/v1/stocktakes/{$documentId}/counts", [
            'counts' => [['line_id' => $lineId, 'counted_quantity' => '10']],
        ])->assertOk();

        $this->postJson("/api/v1/stocktakes/{$documentId}/approve")->assertOk();

        $this->postJson("/api/v1/documents/{$documentId}/void")
            ->assertStatus(422)
            ->assertJsonPath('message', '已审核的盘点单不允许作废，请作废它生成的入库单或出库单');
    }

    public function test_voiding_a_draft_stocktake_leaves_no_trace_on_stock(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $documentId = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated()->json('data.document.id');

        $this->postJson("/api/v1/documents/{$documentId}/void")
            ->assertOk()
            ->assertJsonPath('data.document.status', 'voided');

        $this->assertDatabaseHas('stock_balances', ['location_id' => $location->id, 'quantity' => '10.000']);
    }

    public function test_rejects_updating_a_stocktake_through_the_generic_document_endpoint(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $documentId = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated()->json('data.document.id');

        $this->putJson("/api/v1/documents/{$documentId}", [
            'doc_type' => 'inbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-X', 'location_id' => $location->id, 'quantity' => '1'],
            ],
        ])->assertStatus(422)->assertJsonPath('message', '盘点单的范围不能修改，实盘数量请通过录入接口保存');
    }

    public function test_blind_flag_falls_back_to_the_system_param(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        SystemParams::set(SystemParams::STOCKTAKE_DEFAULT_BLIND, true);

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, [$warehouse->id]));

        $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertCreated()->assertJsonPath('data.document.is_blind', true);
    }

    public function test_hides_the_snapshot_of_a_blind_stocktake_until_it_is_approved(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');

        Sanctum::actingAs($this->userWithPermissions(
            [...self::PERMISSIONS, 'report.stocktake.view'],
            [$warehouse->id],
        ));

        $created = $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
            'is_blind' => true,
        ])->assertCreated()->assertJsonPath('data.document.is_blind', true);

        $documentId = $created->json('data.document.id');
        $lineId = $created->json('data.document.lines.0.id');

        $this->assertNull($created->json('data.document.lines.0.snapshot_quantity'));

        $this->getJson("/api/v1/documents/{$documentId}")
            ->assertOk()
            ->assertJsonPath('data.document.lines.0.snapshot_quantity', null);

        $this->putJson("/api/v1/stocktakes/{$documentId}/counts", [
            'counts' => [['line_id' => $lineId, 'counted_quantity' => '9']],
        ])->assertOk()->assertJsonPath('data.document.lines.0.snapshot_quantity', null);

        $this->getJson('/api/v1/reports/stocktake?warehouse_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonPath('data.0.snapshot_quantity', null)
            ->assertJsonPath('data.0.counted_quantity', '9.000')
            ->assertJsonPath('data.0.difference', null);

        $approved = $this->postJson("/api/v1/stocktakes/{$documentId}/approve")->assertOk();

        $this->assertSame('10.000', $approved->json('data.document.lines.0.snapshot_quantity'));

        $this->getJson('/api/v1/reports/stocktake?warehouse_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonPath('data.0.snapshot_quantity', '10.000')
            ->assertJsonPath('data.0.difference', '-1.000');
    }

    public function test_forbids_stocktake_operations_without_permission(): void
    {
        $warehouse = Warehouse::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(['stocktake.order.view'], [$warehouse->id]));

        $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertForbidden();
    }

    public function test_forbids_stocktake_in_an_unauthorized_warehouse(): void
    {
        $warehouse = Warehouse::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(self::PERMISSIONS, []));

        $this->postJson('/api/v1/stocktakes', [
            'warehouse_id' => $warehouse->id,
            'scope_type' => 'warehouse',
        ])->assertForbidden();
    }
}
