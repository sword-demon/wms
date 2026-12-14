<?php

namespace Database\Factories;

use App\Enums\OutboundWaveDecisionType;
use App\Models\OutboundWave;
use App\Models\OutboundWaveDecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundWaveDecision>
 */
class OutboundWaveDecisionFactory extends Factory
{
    protected $model = OutboundWaveDecision::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outbound_wave_id' => OutboundWave::factory(),
            'actor_id' => User::factory(),
            'decision_type' => OutboundWaveDecisionType::PickingOrder,
            'recommended' => ['task_ids' => []],
            'selected' => ['task_ids' => []],
            'override_reason' => '现场调整',
            'created_at' => now(),
        ];
    }
}
