<?php

namespace App\Http\Resources;

use App\Models\StockBalance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockBalance
 */
class StockBalanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'warehouse_id' => $this->warehouse_id,
            'location_id' => $this->location_id,
            'item_id' => $this->item_id,
            'lot_id' => $this->lot_id,
            'quantity' => $this->quantity,
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'location' => $this->whenLoaded(
                'location',
                fn (): array => LocationResource::make($this->location)->resolve($request),
            ),
            'item' => $this->whenLoaded(
                'item',
                fn (): array => ItemResource::make($this->item)->resolve($request),
            ),
            'lot' => $this->whenLoaded(
                'lot',
                fn (): array => [
                    'id' => $this->lot->id,
                    'lot_no' => $this->lot->lot_no,
                    'production_date' => $this->lot->production_date?->toDateString(),
                    'expiry_date' => $this->lot->expiry_date?->toDateString(),
                ],
            ),
        ];
    }
}
