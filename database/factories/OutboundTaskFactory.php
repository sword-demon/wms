<?php

namespace Database\Factories;

use App\Enums\OutboundTaskStatus;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundTask;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundTask>
 */
class OutboundTaskFactory extends Factory
{
    protected $model = OutboundTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'task_no' => 'OT'.now()->format('Ymd').fake()->unique()->numerify('####'),
            'warehouse_id' => Warehouse::factory(),
            'document_id' => Document::factory()->outbound(),
            'document_line_id' => DocumentLine::factory(),
            'stock_reservation_id' => null,
            'item_id' => Item::factory(),
            'lot_id' => Lot::factory(),
            'location_id' => Location::factory(),
            'priority' => 0,
            'planned_quantity' => '5.000',
            'picked_quantity' => '0.000',
            'short_quantity' => '0.000',
            'cancelled_quantity' => '0.000',
            'remaining_quantity' => '5.000',
            'status' => OutboundTaskStatus::Pending,
            'current_wave_id' => null,
            'idempotency_key' => null,
            'created_by' => User::factory(),
        ];
    }
}
