<?php

namespace App\Http\Resources;

use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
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
            'picked_quantity' => $this->picked_quantity,
            'short_quantity' => $this->short_quantity,
            'cancelled_quantity' => $this->cancelled_quantity,
            'remaining_quantity' => $this->remaining_quantity,
            'short_reason' => $this->short_reason,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'current_wave_id' => $this->current_wave_id,
            'claimed_by' => $this->claimed_by,
            'claimed_at' => $this->claimed_at?->toIso8601String(),
            'reviewed_by' => $this->reviewed_by,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'shipped_by' => $this->shipped_by,
            'shipped_at' => $this->shipped_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'exception_reason' => $this->exception_reason,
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
            'claimer' => $this->whenLoaded(
                'claimer',
                fn (): ?array => $this->claimer === null ? null : [
                    'id' => $this->claimer->id,
                    'name' => $this->claimer->name,
                ],
            ),
            'reviewer' => $this->whenLoaded(
                'reviewer',
                fn (): ?array => $this->reviewer === null ? null : [
                    'id' => $this->reviewer->id,
                    'name' => $this->reviewer->name,
                ],
            ),
            'shipper' => $this->whenLoaded(
                'shipper',
                fn (): ?array => $this->shipper === null ? null : [
                    'id' => $this->shipper->id,
                    'name' => $this->shipper->name,
                ],
            ),
            'canceller' => $this->whenLoaded(
                'canceller',
                fn (): ?array => $this->canceller === null ? null : [
                    'id' => $this->canceller->id,
                    'name' => $this->canceller->name,
                ],
            ),
            'events' => $this->whenLoaded(
                'events',
                fn (): array => $this->events
                    ->map(fn (OutboundTaskEvent $event): array => [
                        'id' => $event->id,
                        'event_type' => $event->event_type,
                        'quantity' => $event->quantity,
                        'actor_id' => $event->actor_id,
                        'actor_type' => $event->actor_type,
                        'payload' => $event->payload,
                        'created_at' => $event->created_at->toIso8601String(),
                    ])
                    ->all(),
            ),
        ];
    }
}
