<?php

namespace Database\Factories;

use App\Models\InboundTaskManualItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundTaskManualItem>
 */
class InboundTaskManualItemFactory extends Factory
{
    protected $model = InboundTaskManualItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'command' => 'aggregate_inbound_tasks',
            'dedupe_key' => 'aggregate:'.fake()->unique()->uuid(),
            'inbound_task_id' => null,
            'warehouse_id' => null,
            'actor_id' => null,
            'status' => 'open',
            'attempts' => 1,
            'error' => '任务失败',
            'context' => [],
            'resolved_by' => null,
            'resolved_at' => null,
        ];
    }
}
