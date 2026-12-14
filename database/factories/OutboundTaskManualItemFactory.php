<?php

namespace Database\Factories;

use App\Models\OutboundTaskManualItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundTaskManualItem>
 */
class OutboundTaskManualItemFactory extends Factory
{
    protected $model = OutboundTaskManualItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'command' => 'ship_outbound_task',
            'dedupe_key' => 'ship:'.fake()->unique()->uuid(),
            'outbound_task_id' => null,
            'warehouse_id' => null,
            'actor_id' => null,
            'status' => 'open',
            'attempts' => 1,
            'error' => '发货失败',
            'context' => [],
            'resolution_note' => null,
            'resolved_by' => null,
            'resolved_at' => null,
        ];
    }
}
