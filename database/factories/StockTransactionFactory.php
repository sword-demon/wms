<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockTransaction;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockTransaction>
 */
class StockTransactionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'warehouse_id' => Warehouse::factory(),
            'location_id' => Location::factory(),
            'item_id' => Item::factory(),
            'lot_id' => Lot::factory(),
            'quantity_before' => '0.000',
            'quantity_change' => '10.000',
            'quantity_after' => '10.000',
            'document_id' => null,
            'document_line_id' => null,
            'operator_id' => null,
            'created_at' => now(),
        ];
    }
}
