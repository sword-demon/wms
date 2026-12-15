<?php

namespace Database\Factories;

use App\Enums\AgentAction;
use App\Enums\AgentCommandStatus;
use App\Models\AgentCommand;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AgentCommand>
 */
class AgentCommandFactory extends Factory
{
    protected $model = AgentCommand::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $key = 'agent-command-'.Str::uuid()->toString();

        return [
            'agent_id' => User::factory()->agent(),
            'triggered_by' => null,
            'action' => AgentAction::AggregateInboundTasks,
            'warehouse_id' => Warehouse::factory(),
            'payload' => [],
            'quantity' => null,
            'idempotency_key' => $key,
            'request_hash' => hash('sha256', $key),
            'status' => AgentCommandStatus::Pending,
            'attempts' => 0,
            'max_attempts' => 3,
            'authorization_snapshot' => null,
            'result' => null,
            'error_code' => null,
            'error_message' => null,
            'started_at' => null,
            'last_attempt_at' => null,
            'finished_at' => null,
        ];
    }
}
