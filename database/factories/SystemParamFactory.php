<?php

namespace Database\Factories;

use App\Models\SystemParam;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SystemParam>
 */
class SystemParamFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => 'default_per_page',
            'value' => '20',
        ];
    }
}
