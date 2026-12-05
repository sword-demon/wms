<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StockBalance>
 */
class StockBalanceFactory extends Factory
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
            'quantity' => '0.000',
        ];
    }

    public function quantity(string $quantity): static
    {
        return $this->state(fn (array $attributes): array => [
            'quantity' => $quantity,
        ]);
    }
}
