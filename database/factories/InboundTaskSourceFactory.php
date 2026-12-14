<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\InboundTask;
use App\Models\InboundTaskSource;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InboundTaskSource>
 */
class InboundTaskSourceFactory extends Factory
{
    protected $model = InboundTaskSource::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $quantity = '10.000';

        return [
            'inbound_task_id' => InboundTask::factory(),
            'document_id' => Document::factory(),
            'document_line_id' => DocumentLine::factory(),
            'warehouse_id' => Warehouse::factory(),
            'item_id' => Item::factory(),
            'lot_id' => Lot::factory(),
            'location_id' => Location::factory(),
            'planned_quantity' => $quantity,
            'completed_quantity' => '0.000',
            'cancelled_quantity' => '0.000',
            'remaining_quantity' => $quantity,
        ];
    }
}
