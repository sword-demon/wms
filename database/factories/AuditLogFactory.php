<?php

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'action' => 'document.approve',
            'target_type' => 'document',
            'target_id' => 1,
            'payload' => ['doc_no' => 'IN202612050001'],
            'ip' => '127.0.0.1',
            'created_at' => now(),
        ];
    }
}
