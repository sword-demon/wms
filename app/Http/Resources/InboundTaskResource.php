<?php

namespace App\Http\Resources;

use App\Models\InboundTask;
use App\Models\InboundTaskEvent;
use App\Models\InboundTaskSource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin InboundTask
 */
class InboundTaskResource extends JsonResource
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
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'origin' => $this->origin->value,
            'origin_label' => $this->origin->label(),
            'rule_version_id' => $this->rule_version_id,
            'strategy_version_id' => $this->strategy_version_id,
            'group_key' => $this->group_key,
            'grouping' => $this->grouping,
            'idempotency_key' => $this->idempotency_key,
            'planned_quantity' => $this->planned_quantity,
            'completed_quantity' => $this->completed_quantity,
            'cancelled_quantity' => $this->cancelled_quantity,
            'remaining_quantity' => $this->remaining_quantity,
            'assigned_to' => $this->assigned_to,
            'assigned_by' => $this->assigned_by,
            'assigned_at' => $this->assigned_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'remark' => $this->remark,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'rule_version' => $this->whenLoaded(
                'ruleVersion',
                fn (): array => InboundTaskRuleVersionResource::make($this->ruleVersion)->resolve($request),
            ),
            'assignee' => $this->whenLoaded(
                'assignee',
                fn (): ?array => $this->assignee === null ? null : [
                    'id' => $this->assignee->id,
                    'name' => $this->assignee->name,
                    'email' => $this->assignee->email,
                ],
            ),
            'sources' => $this->whenLoaded(
                'sources',
                fn (): array => $this->sources
                    ->map(fn (InboundTaskSource $source): array => [
                        'id' => $source->id,
                        'document_id' => $source->document_id,
                        'document_line_id' => $source->document_line_id,
                        'warehouse_id' => $source->warehouse_id,
                        'item_id' => $source->item_id,
                        'lot_id' => $source->lot_id,
                        'location_id' => $source->location_id,
                        'planned_quantity' => $source->planned_quantity,
                        'completed_quantity' => $source->completed_quantity,
                        'cancelled_quantity' => $source->cancelled_quantity,
                        'remaining_quantity' => $source->remaining_quantity,
                        'document' => $source->relationLoaded('document') && $source->document !== null ? [
                            'id' => $source->document->id,
                            'doc_no' => $source->document->doc_no,
                            'doc_type' => $source->document->doc_type->value,
                            'biz_type' => $source->document->biz_type?->value,
                            'status' => $source->document->status->value,
                            'approved_at' => $source->document->approved_at?->toIso8601String(),
                        ] : null,
                        'document_line' => $source->relationLoaded('documentLine') && $source->documentLine !== null ? [
                            'id' => $source->documentLine->id,
                            'quantity' => $source->documentLine->quantity,
                            'remark' => $source->documentLine->remark,
                        ] : null,
                        'item' => $source->relationLoaded('item') && $source->item !== null
                            ? ItemResource::make($source->item)->resolve($request)
                            : null,
                        'lot' => $source->relationLoaded('lot') && $source->lot !== null ? [
                            'id' => $source->lot->id,
                            'lot_no' => $source->lot->lot_no,
                            'production_date' => $source->lot->production_date?->toDateString(),
                            'expiry_date' => $source->lot->expiry_date?->toDateString(),
                        ] : null,
                        'location' => $source->relationLoaded('location') && $source->location !== null
                            ? LocationResource::make($source->location)->resolve($request)
                            : null,
                    ])
                    ->all(),
            ),
            'events' => $this->whenLoaded(
                'events',
                fn (): array => $this->events
                    ->map(fn (InboundTaskEvent $event): array => [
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
