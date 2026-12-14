<?php

namespace App\Http\Resources;

use App\Models\OutboundTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutboundTask
 */
class OutboundTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'task_no' => $this->task_no,
            'warehouse_id' => $this->warehouse_id,
            'document_id' => $this->document_id,
            'document_line_id' => $this->document_line_id,
            'stock_reservation_id' => $this->stock_reservation_id,
            'item_id' => $this->item_id,
            'lot_id' => $this->lot_id,
            'location_id' => $this->location_id,
            'priority' => $this->priority,
            'planned_quantity' => $this->planned_quantity,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'current_wave_id' => $this->current_wave_id,
            'idempotency_key' => $this->idempotency_key,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'document' => $this->whenLoaded(
                'document',
                fn (): ?array => $this->document === null ? null : [
                    'id' => $this->document->id,
                    'doc_no' => $this->document->doc_no,
                    'doc_type' => $this->document->doc_type->value,
                    'biz_type' => $this->document->biz_type?->value,
                    'status' => $this->document->status->value,
                    'partner_id' => $this->document->partner_id,
                    'warehouse_id' => $this->document->warehouse_id,
                    'approved_at' => $this->document->approved_at?->toIso8601String(),
                ],
            ),
            'document_line' => $this->whenLoaded(
                'documentLine',
                fn (): ?array => $this->documentLine === null ? null : [
                    'id' => $this->documentLine->id,
                    'quantity' => $this->documentLine->quantity,
                ],
            ),
            'reservation' => $this->whenLoaded(
                'reservation',
                fn (): ?array => $this->reservation === null ? null : [
                    'id' => $this->reservation->id,
                    'status' => $this->reservation->status,
                    'quantity' => $this->reservation->quantity,
                    'expires_at' => $this->reservation->expires_at->toIso8601String(),
                ],
            ),
            'item' => $this->whenLoaded('item', fn (): array => ItemResource::make($this->item)->resolve($request)),
            'lot' => $this->whenLoaded(
                'lot',
                fn (): ?array => $this->lot === null ? null : [
                    'id' => $this->lot->id,
                    'lot_no' => $this->lot->lot_no,
                    'expiry_date' => $this->lot->expiry_date?->toDateString(),
                ],
            ),
            'location' => $this->whenLoaded(
                'location',
                fn (): array => LocationResource::make($this->location)->resolve($request),
            ),
            'current_wave' => $this->whenLoaded(
                'currentWave',
                fn (): ?array => $this->currentWave === null ? null : [
                    'id' => $this->currentWave->id,
                    'wave_no' => $this->currentWave->wave_no,
                    'status' => $this->currentWave->status->value,
                ],
            ),
        ];
    }
}
