<?php

namespace App\Http\Resources;

use App\Models\TransferRoute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TransferRoute
 */
class TransferRouteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_warehouse_id' => $this->source_warehouse_id,
            'target_warehouse_id' => $this->target_warehouse_id,
            'distance_km' => $this->distance_km,
            'cost_per_unit' => $this->cost_per_unit,
            'is_active' => $this->is_active,
            'source_warehouse' => WarehouseResource::make($this->whenLoaded('sourceWarehouse')),
            'target_warehouse' => WarehouseResource::make($this->whenLoaded('targetWarehouse')),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
