<?php

namespace App\Http\Resources;

use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Location
 */
class LocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'warehouse_id' => $this->warehouse_id,
            'zone_id' => $this->zone_id,
            'code' => $this->code,
            'is_active' => $this->is_active,
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'zone' => $this->whenLoaded(
                'zone',
                fn (): ?array => $this->zone === null ? null : ZoneResource::make($this->zone)->resolve($request),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
