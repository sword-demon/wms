<?php

namespace Database\Factories;

use App\Models\TransferPlanPolicyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransferPlanPolicyVersion>
 */
class TransferPlanPolicyVersionFactory extends Factory
{
    protected $model = TransferPlanPolicyVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'strategy' => 'cross_warehouse_planning',
            'version' => fake()->unique()->numberBetween(1, 99999),
            'status' => 'published',
            'rules' => [
                'cost_weight' => '1.000',
                'distance_weight' => '1.000',
                'max_sources_per_item' => null,
            ],
            'note' => null,
            'created_by' => User::factory(),
            'published_by' => null,
            'published_at' => now(),
            'retired_at' => null,
        ];
    }
}
