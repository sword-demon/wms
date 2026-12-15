<?php

namespace Database\Factories;

use App\Enums\TransferPlanStatus;
use App\Models\TransferPlan;
use App\Models\TransferPlanPolicyVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TransferPlan>
 */
class TransferPlanFactory extends Factory
{
    protected $model = TransferPlan::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $result = ['demands' => [], 'summary' => []];

        return [
            'plan_no' => 'TP'.now()->format('Ymd').fake()->unique()->numerify('####'),
            'status' => TransferPlanStatus::Planned,
            'policy_version_id' => TransferPlanPolicyVersion::factory(),
            'idempotency_key' => 'plan-'.Str::uuid()->toString(),
            'request_hash' => hash('sha256', Str::uuid()->toString()),
            'result' => $result,
            'original_result' => $result,
            'remark' => null,
            'created_by' => User::factory(),
            'confirmed_by' => null,
            'confirmed_at' => null,
        ];
    }
}
