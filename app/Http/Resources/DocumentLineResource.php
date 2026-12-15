<?php

namespace App\Http\Resources;

use App\Models\DocumentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentLine
 */
class DocumentLineResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'item_id' => $this->item_id,
            'lot_id' => $this->lot_id,
            'location_id' => $this->location_id,
            'to_location_id' => $this->to_location_id,
            'quantity' => $this->quantity,
            'snapshot_quantity' => $this->snapshot_quantity,
            'counted_quantity' => $this->counted_quantity,
            'remark' => $this->remark,
            'reservations' => $this->whenLoaded('reservations', fn (): array => $this->reservations
                ->map(fn ($reservation): array => [
                    'id' => $reservation->id,
                    'quantity' => $reservation->quantity,
                    'status' => $reservation->status,
                    'expires_at' => $reservation->expires_at->toIso8601String(),
                ])->all()),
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
            'location' => $this->whenLoaded(
                'location',
                fn (): array => LocationResource::make($this->location)->resolve($request),
            ),
            'to_location' => $this->whenLoaded(
                'toLocation',
                fn (): ?array => $this->toLocation === null ? null : LocationResource::make($this->toLocation)->resolve($request),
            ),
        ];
    }
}
