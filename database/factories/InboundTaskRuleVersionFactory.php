<?php

namespace Database\Factories;

use App\Models\InboundTaskRuleVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundTaskRuleVersion>
 */
class InboundTaskRuleVersionFactory extends Factory
{
    protected $model = InboundTaskRuleVersion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'strategy' => 'inbound_aggregation',
            'version' => fake()->unique()->numberBetween(1, 99999),
            'status' => 'published',
            'rules' => [
                'group_by' => ['biz_type', 'partner_id', 'item_id', 'lot_id', 'location_id'],
                'eligible_biz_types' => [
                    'purchase_inbound',
                    'production_inbound',
                    'return_inbound',
                    'transfer_inbound',
                    'other_inbound',
                ],
                'max_source_age_hours' => null,
                'max_planned_quantity' => null,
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
