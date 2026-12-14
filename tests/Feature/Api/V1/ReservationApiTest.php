<?php

namespace Tests\Feature\Api\V1;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockReservation;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class ReservationApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_releases_reservations_when_outbound_document_is_voided(): void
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
        $user = $this->userWithPermissions(['outbound.order.view', 'outbound.order.update', 'outbound.order.void'], [$warehouse->id]);
        Sanctum::actingAs($user);
        $reservation = $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '6',
            'idempotency_key' => 'void-reservation',
        ])->assertCreated()->json('data.reservation.id');

        $this->postJson("/api/v1/documents/{$document->id}/void")->assertOk();

        $this->assertSame('released', StockReservation::query()->findOrFail($reservation)->status);
        $this->assertSame('10.000', app(StockService::class)->balanceOf($warehouse->id, $location->id, $item->id, $lot->id));
    }

    public function test_consumes_reservation_when_outbound_document_is_approved(): void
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
        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update', 'outbound.order.approve'], [$warehouse->id]));
        $reservationId = $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '6',
            'idempotency_key' => 'approve-reservation',
        ])->assertCreated()->json('data.reservation.id');

        $this->postJson("/api/v1/documents/{$document->id}/approve")->assertOk();

        $this->assertSame('consumed', StockReservation::query()->findOrFail($reservationId)->status);
        $this->assertSame('4.000', app(StockService::class)->balanceOf($warehouse->id, $location->id, $item->id, $lot->id));
    }

    public function test_outbound_approval_cannot_consume_stock_reserved_for_another_document(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $reservedDocument = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $reservedLine = DocumentLine::factory()->for($reservedDocument)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '6',
        ]);
        $approvingDocument = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        DocumentLine::factory()->for($approvingDocument)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '5',
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');
        Sanctum::actingAs($this->userWithPermissions([
            'outbound.order.view', 'outbound.order.update', 'outbound.order.approve',
        ], [$warehouse->id]));
        $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $reservedLine->id,
            'quantity' => '6',
            'idempotency_key' => 'other-document-reservation',
        ])->assertCreated();

        $this->postJson("/api/v1/documents/{$approvingDocument->id}/approve")->assertUnprocessable();

        $this->assertSame('10.000', app(StockService::class)->balanceOf($warehouse->id, $location->id, $item->id, $lot->id));
        $this->assertSame('draft', Document::query()->findOrFail($approvingDocument->id)->status->value);
    }

    public function test_existing_reservation_is_not_returned_to_a_user_without_warehouse_access(): void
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
            'quantity' => '2',
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '5');
        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]));
        $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '2',
            'idempotency_key' => 'private-reservation',
        ])->assertCreated();

        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update']));

        $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '2',
            'idempotency_key' => 'another-private-key',
        ])->assertForbidden();
    }

    public function test_expiration_releases_reservations_idempotently(): void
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
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');
        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]));
        $reservationId = $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '4',
            'idempotency_key' => 'expired-reservation',
        ])->assertCreated()->json('data.reservation.id');
        $this->travel(31)->minutes();

        $this->artisan('stock-reservations:expire')->assertSuccessful();
        $this->artisan('stock-reservations:expire')->assertSuccessful();

        $this->assertSame('expired', StockReservation::query()->findOrFail($reservationId)->status);
    }

    public function test_updating_a_draft_outbound_document_releases_reservations_and_keeps_history(): void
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
            'quantity' => '3',
        ]);
        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '10');
        Sanctum::actingAs($this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]));
        $reservationId = $this->postJson('/api/v1/stock/reservations', [
            'document_line_id' => $line->id,
            'quantity' => '3',
            'idempotency_key' => 'edit-release',
        ])->assertCreated()->json('data.reservation.id');

        $this->putJson("/api/v1/documents/{$document->id}", [
            'doc_type' => 'outbound',
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $location->id,
                'quantity' => '4',
            ]],
        ])->assertOk();

        $this->assertSame('released', StockReservation::query()->findOrFail($reservationId)->status);
        $this->assertDatabaseCount('stock_reservations', 1);
    }

    public function test_document_update_persists_recommendation_and_manual_override_audit(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $otherLocation = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => '2',
        ]);
        $actor = $this->userWithPermissions(['outbound.order.view', 'outbound.order.update'], [$warehouse->id]);
        Sanctum::actingAs($actor);

        $this->putJson("/api/v1/documents/{$document->id}", [
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $otherLocation->id,
                'quantity' => '2',
                'recommendation_decision' => [
                    'type' => 'lot',
                    'recommended' => ['lot_id' => $lot->id, 'location_id' => $location->id, 'quantity' => '2'],
                    'selected' => ['lot_id' => $lot->id, 'location_id' => $otherLocation->id, 'quantity' => '2'],
                    'override_reason' => '现场货架暂不可用',
                ],
            ]],
        ])->assertOk()
            ->assertJsonPath('data.document.recommendation_decisions.0.actor_id', $actor->id)
            ->assertJsonPath('data.document.recommendation_decisions.0.override_reason', '现场货架暂不可用');

        $this->assertDatabaseHas('recommendation_decisions', [
            'document_id' => $document->id,
            'actor_id' => $actor->id,
            'recommendation_type' => 'lot',
            'override_reason' => '现场货架暂不可用',
        ]);

        $this->putJson("/api/v1/documents/{$document->id}", [
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $otherLocation->id,
                'quantity' => '2',
            ]],
        ])->assertOk()
            ->assertJsonCount(1, 'data.document.recommendation_decisions')
            ->assertJsonPath('data.document.recommendation_decisions.0.recommended.location_id', $location->id)
            ->assertJsonPath('data.document.recommendation_decisions.0.selected.location_id', $otherLocation->id);

        $this->putJson("/api/v1/documents/{$document->id}", [
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $location->id,
                'quantity' => '2',
                'recommendation_decision' => [
                    'type' => 'lot',
                    'recommended' => ['lot_id' => $lot->id, 'location_id' => $otherLocation->id, 'quantity' => '2'],
                    'selected' => ['lot_id' => $lot->id, 'location_id' => $location->id, 'quantity' => '2'],
                ],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.recommendation_decision.override_reason']);
    }
}
