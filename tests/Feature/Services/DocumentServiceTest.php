<?php

namespace Tests\Feature\Services;

use App\Enums\BusinessType;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Models\Document;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DocumentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DocumentServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_approving_inbound_document_increases_stock_and_writes_ledger(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();

        $document = app(DocumentService::class)->create($actor, [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-A', 'location_id' => $location->id, 'quantity' => '10'],
            ],
        ]);

        $approved = app(DocumentService::class)->approve($actor, $document);

        $this->assertSame(DocumentStatus::Approved, $approved->status);
        $this->assertSame($actor->id, $approved->approved_by);
        $this->assertSame('10.000', $this->balance($warehouse, $location, $item, 'LOT-A')->quantity);

        $transaction = StockTransaction::query()->sole();
        $this->assertSame('10.000', $transaction->quantity_change);
        $this->assertSame($document->id, $transaction->document_id);
        $this->assertSame($actor->id, $transaction->operator_id);
    }

    public function test_inbound_reuses_the_lot_of_the_same_lot_no(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $service = app(DocumentService::class);

        $payload = [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-A', 'location_id' => $location->id, 'quantity' => '5'],
            ],
        ];

        $service->create($actor, $payload);
        $service->create($actor, $payload);

        $this->assertSame(1, Lot::query()->where('item_id', $item->id)->where('lot_no', 'LOT-A')->count());
    }

    public function test_inbound_requires_expiry_date_for_an_expiry_managed_item(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->expiryManaged()->create();

        try {
            app(DocumentService::class)->create($actor, [
                'doc_type' => DocumentType::Inbound->value,
                'biz_type' => BusinessType::PurchaseInbound->value,
                'warehouse_id' => $warehouse->id,
                'lines' => [
                    ['item_id' => $item->id, 'lot_no' => 'LOT-A', 'location_id' => $location->id, 'quantity' => '5'],
                ],
            ]);
            $this->fail('缺少有效期时应当抛出业务异常');
        } catch (BusinessRuleException $exception) {
            $this->assertArrayHasKey('expiry_date', $exception->errors()['lines'][0]);
        }

        $this->assertSame(0, Document::query()->count());
    }

    public function test_approving_outbound_document_decreases_stock(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = $this->stock($warehouse, $location, $item, 'LOT-A', '10');

        $document = app(DocumentService::class)->create($actor, [
            'doc_type' => DocumentType::Outbound->value,
            'biz_type' => BusinessType::SalesOutbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_id' => $lot->id, 'location_id' => $location->id, 'quantity' => '4'],
            ],
        ]);

        app(DocumentService::class)->approve($actor, $document);

        $this->assertSame('6.000', $this->balance($warehouse, $location, $item, 'LOT-A')->quantity);
    }

    public function test_approving_outbound_document_rolls_back_every_line_when_stock_is_insufficient(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $first = Location::factory()->for($warehouse)->create();
        $second = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $this->stock($warehouse, $first, $item, 'LOT-A', '10');
        $lotB = $this->stock($warehouse, $second, $item, 'LOT-B', '2');

        $document = app(DocumentService::class)->create($actor, [
            'doc_type' => DocumentType::Outbound->value,
            'biz_type' => BusinessType::SalesOutbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_id' => $this->lot($item, 'LOT-A')->id, 'location_id' => $first->id, 'quantity' => '5'],
                ['item_id' => $item->id, 'lot_id' => $lotB->id, 'location_id' => $second->id, 'quantity' => '5'],
            ],
        ]);

        try {
            app(DocumentService::class)->approve($actor, $document);
            $this->fail('库存不足时整单审核应当失败');
        } catch (InsufficientStockException) {
            // 预期
        }

        $this->assertSame(DocumentStatus::Draft, $document->fresh()->status);
        $this->assertSame('10.000', $this->balance($warehouse, $first, $item, 'LOT-A')->quantity);
        $this->assertSame('2.000', $this->balance($warehouse, $second, $item, 'LOT-B')->quantity);
        $this->assertSame(0, StockTransaction::query()->count());
    }

    public function test_voiding_approved_outbound_document_restores_stock_with_a_reversing_ledger_row(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = $this->stock($warehouse, $location, $item, 'LOT-A', '10');
        $service = app(DocumentService::class);

        $document = $service->create($actor, [
            'doc_type' => DocumentType::Outbound->value,
            'biz_type' => BusinessType::SalesOutbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_id' => $lot->id, 'location_id' => $location->id, 'quantity' => '4'],
            ],
        ]);
        $service->approve($actor, $document);

        $voided = $service->void($actor, $document);

        $this->assertSame(DocumentStatus::Voided, $voided->status);
        $this->assertSame('10.000', $this->balance($warehouse, $location, $item, 'LOT-A')->quantity);
        $this->assertSame('4.000', StockTransaction::query()->orderByDesc('id')->first()->quantity_change);
    }

    public function test_voiding_approved_inbound_document_fails_when_stock_was_already_consumed(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $service = app(DocumentService::class);

        $inbound = $service->create($actor, [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-A', 'location_id' => $location->id, 'quantity' => '10'],
            ],
        ]);
        $service->approve($actor, $inbound);

        $outbound = $service->create($actor, [
            'doc_type' => DocumentType::Outbound->value,
            'biz_type' => BusinessType::SalesOutbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_id' => $this->lot($item, 'LOT-A')->id, 'location_id' => $location->id, 'quantity' => '8'],
            ],
        ]);
        $service->approve($actor, $outbound);

        $this->expectException(InsufficientStockException::class);

        $service->void($actor, $inbound);
    }

    public function test_approving_move_document_moves_stock_between_locations(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $from = Location::factory()->for($warehouse)->create();
        $to = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = $this->stock($warehouse, $from, $item, 'LOT-A', '10');

        $document = app(DocumentService::class)->create($actor, [
            'doc_type' => DocumentType::Move->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                [
                    'item_id' => $item->id,
                    'lot_id' => $lot->id,
                    'location_id' => $from->id,
                    'to_location_id' => $to->id,
                    'quantity' => '3',
                ],
            ],
        ]);

        app(DocumentService::class)->approve($actor, $document);

        $this->assertSame('7.000', $this->balance($warehouse, $from, $item, 'LOT-A')->quantity);
        $this->assertSame('3.000', $this->balance($warehouse, $to, $item, 'LOT-A')->quantity);
    }

    public function test_approving_transfer_document_generates_draft_outbound_and_inbound_documents(): void
    {
        $actor = $this->actor();
        $source = $this->warehouseFor($actor);
        $target = $this->warehouseFor($actor);
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $item = Item::factory()->create();
        $lot = $this->stock($source, $sourceLocation, $item, 'LOT-A', '10');

        $transfer = app(DocumentService::class)->create($actor, [
            'doc_type' => DocumentType::Transfer->value,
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
        ]);

        app(DocumentService::class)->approve($actor, $transfer);

        $children = $transfer->generatedDocuments()->orderBy('doc_type')->get();

        $this->assertCount(2, $children);
        $this->assertSame(DocumentType::Inbound, $children[0]->doc_type);
        $this->assertSame(BusinessType::TransferInbound, $children[0]->biz_type);
        $this->assertSame($target->id, $children[0]->warehouse_id);
        $this->assertSame($targetLocation->id, $children[0]->lines()->sole()->location_id);
        $this->assertSame(DocumentType::Outbound, $children[1]->doc_type);
        $this->assertSame($source->id, $children[1]->warehouse_id);
        $this->assertSame(DocumentStatus::Draft, $children[0]->status);
        $this->assertSame('10.000', $this->balance($source, $sourceLocation, $item, 'LOT-A')->quantity);
    }

    public function test_transfer_stock_stays_in_transit_until_the_inbound_child_is_approved(): void
    {
        $actor = $this->actor();
        $source = $this->warehouseFor($actor);
        $target = $this->warehouseFor($actor);
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $item = Item::factory()->create();
        $lot = $this->stock($source, $sourceLocation, $item, 'LOT-A', '10');
        $service = app(DocumentService::class);

        $transfer = $service->create($actor, [
            'doc_type' => DocumentType::Transfer->value,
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
        ]);
        $service->approve($actor, $transfer);

        $outbound = $transfer->generatedDocuments()->where('doc_type', DocumentType::Outbound->value)->sole();
        $inbound = $transfer->generatedDocuments()->where('doc_type', DocumentType::Inbound->value)->sole();

        $service->approve($actor, $outbound);

        $this->assertSame('4.000', $this->balance($source, $sourceLocation, $item, 'LOT-A')->quantity);
        $this->assertNull($this->balanceOrNull($target, $targetLocation, $item, 'LOT-A'));

        $service->approve($actor, $inbound);

        $this->assertSame('6.000', $this->balance($target, $targetLocation, $item, 'LOT-A')->quantity);
    }

    public function test_voiding_transfer_fails_when_a_generated_document_is_approved(): void
    {
        $actor = $this->actor();
        $transfer = $this->approvedTransfer($actor);
        $outbound = $transfer->generatedDocuments()->where('doc_type', DocumentType::Outbound->value)->sole();

        app(DocumentService::class)->approve($actor, $outbound);

        $this->expectException(BusinessRuleException::class);

        app(DocumentService::class)->void($actor, $transfer);
    }

    public function test_voiding_transfer_voids_its_generated_draft_documents(): void
    {
        $actor = $this->actor();
        $transfer = $this->approvedTransfer($actor);

        $voided = app(DocumentService::class)->void($actor, $transfer);

        $this->assertSame(DocumentStatus::Voided, $voided->status);
        $this->assertSame(2, $transfer->generatedDocuments()->where('status', DocumentStatus::Voided->value)->count());
    }

    public function test_voiding_a_document_generated_by_a_transfer_is_rejected(): void
    {
        $actor = $this->actor();
        $transfer = $this->approvedTransfer($actor);
        $outbound = $transfer->generatedDocuments()->where('doc_type', DocumentType::Outbound->value)->sole();

        $this->expectException(BusinessRuleException::class);

        app(DocumentService::class)->void($actor, $outbound);
    }

    public function test_approved_document_cannot_be_approved_again(): void
    {
        $actor = $this->actor();
        $warehouse = $this->warehouseFor($actor);
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $service = app(DocumentService::class);

        $document = $service->create($actor, [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-A', 'location_id' => $location->id, 'quantity' => '1'],
            ],
        ]);
        $service->approve($actor, $document);

        $this->expectException(BusinessRuleException::class);

        $service->approve($actor, $document);
    }

    public function test_creating_a_document_for_an_unauthorized_warehouse_is_forbidden(): void
    {
        $actor = $this->actor();
        $other = Warehouse::factory()->create();
        $location = Location::factory()->for($other)->create();
        $item = Item::factory()->create();

        $this->expectException(AuthorizationException::class);

        app(DocumentService::class)->create($actor, [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $other->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-A', 'location_id' => $location->id, 'quantity' => '1'],
            ],
        ]);
    }

    private function actor(): User
    {
        return User::factory()->create();
    }

    private function warehouseFor(User $actor): Warehouse
    {
        $warehouse = Warehouse::factory()->create();
        $actor->warehouses()->attach($warehouse->id);

        return $warehouse;
    }

    private function approvedTransfer(User $actor): Document
    {
        $source = $this->warehouseFor($actor);
        $target = $this->warehouseFor($actor);
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $item = Item::factory()->create();
        $lot = $this->stock($source, $sourceLocation, $item, 'LOT-A', '10');
        $service = app(DocumentService::class);

        $transfer = $service->create($actor, [
            'doc_type' => DocumentType::Transfer->value,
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
        ]);

        return $service->approve($actor, $transfer);
    }

    private function stock(Warehouse $warehouse, Location $location, Item $item, string $lotNo, string $quantity): Lot
    {
        $lot = Lot::factory()->for($item)->create(['lot_no' => $lotNo]);

        StockBalance::factory()->create([
            'warehouse_id' => $warehouse->id,
            'location_id' => $location->id,
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'quantity' => $quantity,
        ]);

        return $lot;
    }

    private function lot(Item $item, string $lotNo): Lot
    {
        return Lot::query()->where('item_id', $item->id)->where('lot_no', $lotNo)->firstOrFail();
    }

    private function balance(Warehouse $warehouse, Location $location, Item $item, string $lotNo): StockBalance
    {
        return StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('location_id', $location->id)
            ->where('item_id', $item->id)
            ->where('lot_id', $this->lot($item, $lotNo)->id)
            ->firstOrFail();
    }

    private function balanceOrNull(Warehouse $warehouse, Location $location, Item $item, string $lotNo): ?StockBalance
    {
        return StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('location_id', $location->id)
            ->where('item_id', $item->id)
            ->where('lot_id', $this->lot($item, $lotNo)->id)
            ->first();
    }
}
