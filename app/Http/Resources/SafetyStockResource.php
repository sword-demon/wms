<?php

namespace App\Http\Resources;

use App\Models\SafetyStock;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SafetyStock
 */
class SafetyStockResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'warehouse_id' => $this->warehouse_id,
            'item_id' => $this->item_id,
            'quantity' => $this->quantity,
            'warehouse' => WarehouseResource::make($this->whenLoaded('warehouse')),
            'item' => ItemResource::make($this->whenLoaded('item')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
