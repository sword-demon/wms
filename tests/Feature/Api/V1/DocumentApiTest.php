<?php

namespace Tests\Feature\Api\V1;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class DocumentApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_creates_and_approves_an_inbound_document(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(
            ['inbound.order.view', 'inbound.order.create', 'inbound.order.approve'],
            [$warehouse->id],
        ));

        $created = $this->postJson('/api/v1/documents', [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-1', 'location_id' => $location->id, 'quantity' => '8'],
            ],
        ])->assertCreated()->assertJsonPath('data.document.status', 'draft');

        $documentId = $created->json('data.document.id');

        $this->postJson("/api/v1/documents/{$documentId}/approve")
            ->assertOk()
            ->assertJsonPath('data.document.status', 'approved');

        $this->assertDatabaseHas('stock_balances', [
            'warehouse_id' => $warehouse->id,
            'location_id' => $location->id,
            'item_id' => $item->id,
            'quantity' => '8',
        ]);
        $this->assertDatabaseHas('stock_transactions', ['document_id' => $documentId, 'quantity_change' => '8']);
    }

    public function test_forbids_creating_an_outbound_document_without_the_outbound_permission(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        Sanctum::actingAs($this->userWithPermissions(['inbound.order.create'], [$warehouse->id]));

        $this->postJson('/api/v1/documents', [
            'doc_type' => DocumentType::Outbound->value,
            'biz_type' => BusinessType::SalesOutbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_id' => $lot->id, 'location_id' => $location->id, 'quantity' => '1'],
            ],
        ])->assertForbidden();

        $this->assertDatabaseCount('documents', 0);
    }

    public function test_forbids_approving_a_document_in_an_unauthorized_warehouse(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        $document = Document::factory()->inbound()->create(['warehouse_id' => $warehouse->id]);
        $document->lines()->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '5',
        ]);

        Sanctum::actingAs($this->userWithPermissions(['inbound.order.view', 'inbound.order.approve'], []));

        $this->postJson("/api/v1/documents/{$document->id}/approve")->assertForbidden();
        $this->assertSame('draft', $document->fresh()->status->value);
    }

    public function test_rejects_approval_when_stock_is_insufficient_with_422(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $document->lines()->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '5',
        ]);

        Sanctum::actingAs($this->userWithPermissions(
            ['outbound.order.view', 'outbound.order.approve'],
            [$warehouse->id],
        ));

        $this->postJson("/api/v1/documents/{$document->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '库存不足'));

        $this->assertSame('draft', $document->fresh()->status->value);
        $this->assertDatabaseCount('stock_balances', 0);
    }

    public function test_voiding_an_approved_document_restores_stock(): void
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
            'quantity' => '10',
        ]);

        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $document->lines()->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '4',
        ]);

        Sanctum::actingAs($this->userWithPermissions(
            ['outbound.order.view', 'outbound.order.approve', 'outbound.order.void'],
            [$warehouse->id],
        ));

        $this->postJson("/api/v1/documents/{$document->id}/approve")->assertOk();
        $this->postJson("/api/v1/documents/{$document->id}/void")
            ->assertOk()
            ->assertJsonPath('data.document.status', 'voided');

        $this->assertDatabaseHas('stock_balances', [
            'warehouse_id' => $warehouse->id,
            'location_id' => $location->id,
            'item_id' => $item->id,
            'quantity' => '10',
        ]);
    }

    public function test_rejects_a_document_without_lines_with_422(): void
    {
        $warehouse = Warehouse::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(['inbound.order.create'], [$warehouse->id]));

        $this->postJson('/api/v1/documents', [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('lines');
    }

    public function test_rejects_a_line_whose_location_belongs_to_another_warehouse_with_422(): void
    {
        $warehouse = Warehouse::factory()->create();
        $otherLocation = Location::factory()->create();
        $item = Item::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(['inbound.order.create'], [$warehouse->id]));

        $this->postJson('/api/v1/documents', [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-1', 'location_id' => $otherLocation->id, 'quantity' => '1'],
            ],
        ])->assertStatus(422)->assertJsonPath('errors.lines.0.location_id.0', '库位不属于所选仓库');
    }

    public function test_lists_only_document_types_the_user_can_view(): void
    {
        $warehouse = Warehouse::factory()->create();
        Document::factory()->inbound()->create(['warehouse_id' => $warehouse->id]);
        Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);

        Sanctum::actingAs($this->userWithPermissions(['inbound.order.view'], [$warehouse->id]));

        $response = $this->getJson('/api/v1/documents')->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame('inbound', $response->json('data.0.doc_type'));

        $this->getJson('/api/v1/documents?doc_type=outbound')->assertForbidden();
    }
}
