<?php

namespace Database\Factories;

use App\Enums\StrategyType;
use App\Enums\StrategyVersionStatus;
use App\Models\CustomStrategyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomStrategyVersion>
 */
class CustomStrategyVersionFactory extends Factory
{
    protected $model = CustomStrategyVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'strategy_type' => StrategyType::Recommendation,
            'version' => fake()->unique()->numberBetween(1, 999999),
            'status' => StrategyVersionStatus::Draft,
            'rules' => [
                'filters' => null,
                'sorts' => [],
                'weights' => [],
                'thresholds' => [],
            ],
            'note' => null,
            'created_by' => User::factory(),
            'updated_by' => null,
            'published_by' => null,
            'published_at' => null,
            'disabled_by' => null,
            'disabled_at' => null,
            'previous_version_id' => null,
            'rollback_of_id' => null,
            'diff' => null,
        ];
    }
}
