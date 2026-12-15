<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\SafetyStock;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SafetyStock>
 */
class SafetyStockFactory extends Factory
{
    protected $model = SafetyStock::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'warehouse_id' => Warehouse::factory(),
            'item_id' => Item::factory(),
            'quantity' => '0.000',
        ];
    }
}
