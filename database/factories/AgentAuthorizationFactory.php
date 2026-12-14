<?php

namespace Database\Factories;

use App\Models\AgentAuthorization;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AgentAuthorization>
 */
class AgentAuthorizationFactory extends Factory
{
    protected $model = AgentAuthorization::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'warehouse_id' => Warehouse::factory(),
            'action' => 'create_transfer',
            'max_quantity' => '10.000',
            'is_active' => true,
            'granted_by' => null,
            'revoked_by' => null,
            'revoked_at' => null,
        ];
    }
}
