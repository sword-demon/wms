<?php

namespace Database\Factories;

use App\Enums\InboundTaskOrigin;
use App\Enums\InboundTaskStatus;
use App\Models\InboundTask;
use App\Models\InboundTaskRuleVersion;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundTask>
 */
class InboundTaskFactory extends Factory
{
    protected $model = InboundTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = '10.000';

        return [
            'task_no' => 'IT'.now()->format('Ymd').fake()->unique()->numerify('####'),
            'warehouse_id' => Warehouse::factory(),
            'status' => InboundTaskStatus::Pending,
            'rule_version_id' => InboundTaskRuleVersion::factory(),
            'origin' => InboundTaskOrigin::Aggregation,
            'group_key' => str_repeat('a', 64),
            'grouping' => ['item_id' => 1],
            'idempotency_key' => null,
            'planned_quantity' => $quantity,
            'completed_quantity' => '0.000',
            'cancelled_quantity' => '0.000',
            'remaining_quantity' => $quantity,
            'assigned_to' => null,
            'assigned_by' => null,
            'assigned_at' => null,
            'completed_at' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'remark' => null,
            'created_by' => User::factory(),
        ];
    }
}
