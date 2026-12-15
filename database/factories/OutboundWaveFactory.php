<?php

namespace Database\Factories;

use App\Enums\OutboundWaveStatus;
use App\Enums\PickingStrategy;
use App\Models\OutboundWave;
use App\Models\OutboundWaveRuleVersion;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundWave>
 */
class OutboundWaveFactory extends Factory
{
    protected $model = OutboundWave::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'wave_no' => 'WV'.now()->format('Ymd').fake()->unique()->numerify('####'),
            'warehouse_id' => Warehouse::factory(),
            'status' => OutboundWaveStatus::Planned,
            'rule_version_id' => OutboundWaveRuleVersion::factory(),
            'requested_rule_version_id' => null,
            'picking_strategy' => PickingStrategy::ByOrder,
            'request_hash' => str_repeat('b', 64),
            'idempotency_key' => null,
            'task_count' => 0,
            'planned_quantity' => '0.000',
            'remark' => null,
            'release_snapshot' => null,
            'created_by' => User::factory(),
            'released_by' => null,
            'released_at' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
        ];
    }
}
