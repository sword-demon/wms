<?php

namespace Database\Factories;

use App\Models\OutboundTask;
use App\Models\OutboundWave;
use App\Models\OutboundWaveTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundWaveTask>
 */
class OutboundWaveTaskFactory extends Factory
{
    protected $model = OutboundWaveTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outbound_wave_id' => OutboundWave::factory(),
            'outbound_task_id' => OutboundTask::factory(),
            'planned_quantity' => '5.000',
            'priority' => 0,
        ];
    }
}
