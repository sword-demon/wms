<?php

namespace Database\Factories;

use App\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'role-'.fake()->unique()->numerify('####'),
            'name' => fake()->jobTitle(),
            'description' => null,
            'is_super' => false,
        ];
    }

    public function super(): static
    {
        return $this->state(fn (array $attributes): array => [
            'code' => 'super-admin',
            'name' => '超级管理员',
            'is_super' => true,
        ]);
    }
}
