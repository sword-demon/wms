<?php

namespace Database\Factories;

use App\Models\Warehouse;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Zone>
 */
class ZoneFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'warehouse_id' => Warehouse::factory(),
            'code' => 'Z-'.fake()->unique()->numerify('##'),
            'name' => fake()->word().'区',
            'is_active' => true,
        ];
    }
}
