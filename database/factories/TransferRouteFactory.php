<?php

namespace Database\Factories;

use App\Models\TransferRoute;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransferRoute>
 */
class TransferRouteFactory extends Factory
{
    protected $model = TransferRoute::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_warehouse_id' => Warehouse::factory(),
            'target_warehouse_id' => Warehouse::factory(),
            'distance_km' => '10.000',
            'cost_per_unit' => '1.000',
            'is_active' => true,
        ];
    }
}
