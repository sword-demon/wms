<?php

namespace Database\Factories;

use App\Models\OutboundWaveRuleVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundWaveRuleVersion>
 */
class OutboundWaveRuleVersionFactory extends Factory
{
    protected $model = OutboundWaveRuleVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'strategy' => 'outbound_wave',
            'version' => fake()->unique()->numberBetween(1, 99999),
            'status' => 'published',
            'rules' => [
                'filters' => [
                    'warehouse_ids' => [],
                    'biz_types' => [],
                    'partner_ids' => [],
                    'priority_min' => null,
                ],
                'window_hours' => null,
                'max_tasks' => null,
                'max_total_quantity' => null,
                'allowed_strategies' => ['by_order', 'aggregate'],
                'default_strategy' => 'by_order',
                'max_lines_per_pick_list' => null,
            ],
            'note' => null,
            'created_by' => User::factory(),
            'published_by' => null,
            'published_at' => now(),
            'retired_at' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function withRules(array $rules): static
    {
        return $this->state(fn (): array => ['rules' => $rules]);
    }
}
