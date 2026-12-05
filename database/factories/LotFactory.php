<?php

namespace Database\Factories;

use App\Models\Item;
use App\Models\Lot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lot>
 */
class LotFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'item_id' => Item::factory(),
            'lot_no' => 'LOT-'.fake()->unique()->numerify('######'),
            'production_date' => now()->subMonths(2)->toDateString(),
            'expiry_date' => now()->addMonths(10)->toDateString(),
        ];
    }

    public function expiringInDays(int $days): static
    {
        return $this->state(fn (array $attributes): array => [
            'expiry_date' => now()->addDays($days)->toDateString(),
        ]);
    }
}
