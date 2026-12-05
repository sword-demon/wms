<?php

namespace Database\Factories;

use App\Enums\PartnerType;
use App\Models\Partner;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Partner>
 */
class PartnerFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'P-'.fake()->unique()->numerify('####'),
            'name' => fake()->company(),
            'type' => fake()->randomElement(PartnerType::cases()),
            'contact' => fake()->phoneNumber(),
            'is_active' => true,
        ];
    }

    public function ofType(PartnerType $type): static
    {
        return $this->state(fn (array $attributes): array => [
            'type' => $type,
        ]);
    }
}
