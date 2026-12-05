<?php

namespace Tests\Feature\Api\V1;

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

class TransferApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_approving_a_transfer_generates_two_documents_and_lists_them_as_in_transit(): void
    {
        $source = Warehouse::factory()->create();
        $target = Warehouse::factory()->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        StockBalance::factory()->create([
            'warehouse_id' => $source->id,
            'location_id' => $sourceLocation->id,
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'quantity' => '10',
        ]);

        Sanctum::actingAs($this->userWithPermissions(
            ['stock.transfer.view', 'stock.transfer.create', 'stock.transfer.approve', 'outbound.order.approve'],
            [$source->id, $target->id],
        ));

        $created = $this->postJson('/api/v1/transfers', [
            'warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'lines' => [
                [
                    'item_id' => $item->id,
                    'lot_id' => $lot->id,
                    'location_id' => $sourceLocation->id,
                    'to_location_id' => $targetLocation->id,
                    'quantity' => '6',
                ],
            ],
        ])->assertCreated();

        $transferId = $created->json('data.document.id');

        $approved = $this->postJson("/api/v1/transfers/{$transferId}/approve")->assertOk();

        $this->assertCount(2, $approved->json('data.document.generated_documents'));
        $this->assertSame('draft', $approved->json('data.document.generated_documents.0.status'));

        $outboundId = collect($approved->json('data.document.generated_documents'))
            ->firstWhere('doc_type', DocumentType::Outbound->value)['id'];

        $this->postJson("/api/v1/documents/{$outboundId}/approve")->assertOk();

        $inTransit = $this->getJson('/api/v1/stock/in-transit')->assertOk();

        $this->assertSame(1, $inTransit->json('meta.total'));
        $this->assertSame($transferId, $inTransit->json('data.0.transfer_id'));
        $this->assertSame('6.000', $inTransit->json('data.0.lines.0.quantity'));
        $this->assertDatabaseHas('stock_balances', [
            'warehouse_id' => $source->id,
            'location_id' => $sourceLocation->id,
            'quantity' => '4',
        ]);
    }

    public function test_voiding_a_transfer_with_an_approved_outbound_returns_422(): void
    {
        $source = Warehouse::factory()->create();
        $target = Warehouse::factory()->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        StockBalance::factory()->create([
            'warehouse_id' => $source->id,
            'location_id' => $sourceLocation->id,
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'quantity' => '10',
        ]);

        Sanctum::actingAs($this->userWithPermissions(
            ['stock.transfer.view', 'stock.transfer.create', 'stock.transfer.approve', 'stock.transfer.void', 'outbound.order.approve'],
            [$source->id, $target->id],
        ));

        $transferId = $this->postJson('/api/v1/transfers', [
            'warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'lines' => [
                [
                    'item_id' => $item->id,
                    'lot_id' => $lot->id,
                    'location_id' => $sourceLocation->id,
                    'to_location_id' => $targetLocation->id,
                    'quantity' => '6',
                ],
            ],
        ])->json('data.document.id');

        $approved = $this->postJson("/api/v1/transfers/{$transferId}/approve")->assertOk();
        $outboundId = collect($approved->json('data.document.generated_documents'))
            ->firstWhere('doc_type', DocumentType::Outbound->value)['id'];
        $this->postJson("/api/v1/documents/{$outboundId}/approve")->assertOk();

        $this->postJson("/api/v1/transfers/{$transferId}/void")
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '在途'));

        $this->assertSame('approved', Document::query()->findOrFail($transferId)->status->value);
    }

    public function test_forbids_a_transfer_to_a_warehouse_the_user_cannot_access(): void
    {
        $source = Warehouse::factory()->create();
        $target = Warehouse::factory()->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        Sanctum::actingAs($this->userWithPermissions(['stock.transfer.create'], [$source->id]));

        $this->postJson('/api/v1/transfers', [
            'warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'lines' => [
                [
                    'item_id' => $item->id,
                    'lot_id' => $lot->id,
                    'location_id' => $sourceLocation->id,
                    'to_location_id' => $targetLocation->id,
                    'quantity' => '1',
                ],
            ],
        ])->assertForbidden();
    }
}
