<?php

namespace Database\Factories;

use App\Models\TransferPlan;
use App\Models\TransferPlanAdjustment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransferPlanAdjustment>
 */
class TransferPlanAdjustmentFactory extends Factory
{
    protected $model = TransferPlanAdjustment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'transfer_plan_id' => TransferPlan::factory(),
            'actor_id' => User::factory(),
            'original_result' => ['demands' => []],
            'adjusted_result' => ['demands' => []],
            'reason' => '人工调整',
            'created_at' => now(),
        ];
    }
}
