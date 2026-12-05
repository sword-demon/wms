<?php

namespace Database\Factories;

use App\Models\Item;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Item>
 */
class ItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sku' => 'SKU-'.fake()->unique()->numerify('#####'),
            'name' => fake()->words(2, true),
            'category_id' => null,
            'barcode' => null,
            'unit' => '件',
            'is_expiry_managed' => false,
            'is_active' => true,
        ];
    }

    public function expiryManaged(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_expiry_managed' => true,
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }
}
