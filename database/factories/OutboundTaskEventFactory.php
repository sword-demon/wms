<?php

namespace Database\Factories;

use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundTaskEvent>
 */
class OutboundTaskEventFactory extends Factory
{
    protected $model = OutboundTaskEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outbound_task_id' => OutboundTask::factory(),
            'event_type' => 'claimed',
            'quantity' => null,
            'actor_id' => User::factory(),
            'actor_type' => 'user',
            'idempotency_key' => null,
            'payload' => [],
            'created_at' => now(),
        ];
    }
}
