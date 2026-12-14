<?php

namespace Database\Factories;

use App\Models\InboundTask;
use App\Models\InboundTaskEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundTaskEvent>
 */
class InboundTaskEventFactory extends Factory
{
    protected $model = InboundTaskEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inbound_task_id' => InboundTask::factory(),
            'event_type' => 'created',
            'quantity' => '10.000',
            'actor_id' => User::factory(),
            'actor_type' => 'user',
            'idempotency_key' => null,
            'payload' => [],
            'created_at' => now(),
        ];
    }
}
