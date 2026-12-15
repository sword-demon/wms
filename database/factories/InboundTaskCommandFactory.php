<?php

namespace Database\Factories;

use App\Models\InboundTaskCommand;
use App\Models\InboundTaskRuleVersion;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundTaskCommand>
 */
class InboundTaskCommandFactory extends Factory
{
    protected $model = InboundTaskCommand::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'idempotency_key' => 'command-'.fake()->unique()->uuid(),
            'command' => 'aggregate',
            'actor_id' => User::factory(),
            'warehouse_id' => Warehouse::factory(),
            'requested_rule_version_id' => null,
            'resolved_rule_version_id' => InboundTaskRuleVersion::factory(),
            'result' => [
                'task_ids' => [],
                'eligible_lines' => 0,
                'skipped_lines' => 0,
            ],
        ];
    }
}
