<?php

namespace Database\Factories;

use App\Models\AgentCommand;
use App\Models\AgentManualItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentManualItem>
 */
class AgentManualItemFactory extends Factory
{
    protected $model = AgentManualItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'agent_command_id' => AgentCommand::factory(),
            'dedupe_key' => 'agent-manual-'.fake()->unique()->numerify('########'),
            'agent_id' => null,
            'triggered_by' => null,
            'warehouse_id' => null,
            'action' => 'aggregate_inbound_tasks',
            'status' => 'open',
            'attempts' => 1,
            'error_code' => 'business_conflict',
            'last_error' => '示例失败',
            'context' => [],
            'resolution_note' => null,
            'resolved_by' => null,
            'resolved_at' => null,
        ];
    }
}
