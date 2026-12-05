<?php

namespace Tests\Feature\Services;

use App\Exceptions\InsufficientStockException;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_increase_creates_balance_and_appends_one_ledger_row(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $operator = User::factory()->create();

        $transaction = app(StockService::class)->change(
            $warehouse->id,
            $location->id,
            $item->id,
            $lot->id,
            '12.5',
            null,
            null,
            $operator->id,
        );

        $this->assertSame('0.000', $transaction->quantity_before);
        $this->assertSame('12.500', $transaction->quantity_change);
        $this->assertSame('12.500', $transaction->quantity_after);
        $this->assertSame('12.500', $this->balance($warehouse, $location, $item, $lot)->quantity);
        $this->assertSame(1, StockTransaction::query()->count());
    }

    public function test_decrease_rejects_when_balance_is_insufficient(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '5');

        try {
            app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '-6');
            $this->fail('库存不足时应当抛出异常');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('库存不足', $exception->getMessage());
        }

        $this->assertSame('5.000', $this->balance($warehouse, $location, $item, $lot)->quantity);
        $this->assertSame(1, StockTransaction::query()->count());
    }

    public function test_decrease_fails_when_no_balance_row_exists(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        $this->expectException(InsufficientStockException::class);

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '-1');
    }

    public function test_zero_change_is_rejected(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();

        $this->expectException(InsufficientStockException::class);

        app(StockService::class)->change($warehouse->id, $location->id, $item->id, $lot->id, '0');
    }

    public function test_ledger_records_before_and_after_for_each_change(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);

        $stock->change($warehouse->id, $location->id, $item->id, $lot->id, '10');
        $stock->change($warehouse->id, $location->id, $item->id, $lot->id, '-3.25');

        $transactions = StockTransaction::query()->orderBy('id')->get();

        $this->assertSame('0.000', $transactions[0]->quantity_before);
        $this->assertSame('10.000', $transactions[0]->quantity_after);
        $this->assertSame('10.000', $transactions[1]->quantity_before);
        $this->assertSame('-3.250', $transactions[1]->quantity_change);
        $this->assertSame('6.750', $transactions[1]->quantity_after);
        $this->assertSame('6.750', $this->balance($warehouse, $location, $item, $lot)->quantity);
    }

    private function balance(Warehouse $warehouse, Location $location, Item $item, Lot $lot): StockBalance
    {
        return StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('location_id', $location->id)
            ->where('item_id', $item->id)
            ->where('lot_id', $lot->id)
            ->firstOrFail();
    }
}
