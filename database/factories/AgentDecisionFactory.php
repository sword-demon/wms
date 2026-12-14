<?php

namespace Database\Factories;

use App\Enums\AgentDecisionStatus;
use App\Enums\StrategyType;
use App\Models\AgentDecision;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AgentDecision>
 */
class AgentDecisionFactory extends Factory
{
    protected $model = AgentDecision::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'scenario' => StrategyType::Recommendation,
            'warehouse_id' => Warehouse::factory(),
            'triggered_by' => User::factory(),
            'agent_id' => null,
            'idempotency_key' => null,
            'request_hash' => hash('sha256', Str::uuid()->toString()),
            'parameters' => [],
            'context_summary' => ['candidate_count' => 0],
            'context_hash' => hash('sha256', Str::uuid()->toString()),
            'strategy_version_id' => null,
            'prompt_version' => 'wms-agent-v1',
            'provider' => null,
            'model' => null,
            'status' => AgentDecisionStatus::Completed,
            'baseline' => ['summary' => '', 'recommendations' => [], 'data_limits' => []],
            'suggestion' => null,
            'override' => null,
            'validation_errors' => null,
            'tool_calls' => [],
            'usage' => null,
            'attempts' => 1,
            'duration_ms' => 0,
            'error_code' => null,
            'error_message' => null,
            'overridden_by' => null,
            'overridden_at' => null,
        ];
    }
}
