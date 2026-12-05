<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocumentLine>
 */
class DocumentLineFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_id' => Document::factory(),
            'item_id' => Item::factory(),
            'lot_id' => Lot::factory(),
            'location_id' => Location::factory(),
            'to_location_id' => null,
            'quantity' => '10.000',
            'snapshot_quantity' => null,
            'counted_quantity' => null,
            'remark' => null,
        ];
    }
}
