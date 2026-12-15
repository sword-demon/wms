<?php

namespace App\Http\Resources;

use App\Models\OutboundWave;
use App\Models\OutboundWaveDecision;
use App\Models\OutboundWaveTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutboundWave
 */
class OutboundWaveResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'wave_no' => $this->wave_no,
            'warehouse_id' => $this->warehouse_id,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'rule_version_id' => $this->rule_version_id,
            'strategy_version_id' => $this->strategy_version_id,
            'requested_rule_version_id' => $this->requested_rule_version_id,
            'picking_strategy' => $this->picking_strategy->value,
            'picking_strategy_label' => $this->picking_strategy->label(),
            'idempotency_key' => $this->idempotency_key,
            'task_count' => $this->task_count,
            'planned_quantity' => $this->planned_quantity,
            'remark' => $this->remark,
            'release_snapshot' => $this->release_snapshot,
            'created_by' => $this->created_by,
            'released_by' => $this->released_by,
            'released_at' => $this->released_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'rule_version' => $this->whenLoaded(
                'ruleVersion',
                fn (): array => OutboundWaveRuleVersionResource::make($this->ruleVersion)->resolve($request),
            ),
            'creator' => $this->whenLoaded(
                'creator',
                fn (): array => ['id' => $this->creator->id, 'name' => $this->creator->name],
            ),
            'releaser' => $this->whenLoaded(
                'releaser',
                fn (): ?array => $this->releaser === null ? null : ['id' => $this->releaser->id, 'name' => $this->releaser->name],
            ),
            'canceller' => $this->whenLoaded(
                'canceller',
                fn (): ?array => $this->canceller === null ? null : ['id' => $this->canceller->id, 'name' => $this->canceller->name],
            ),
            'task_links' => $this->whenLoaded(
                'taskLinks',
                fn (): array => $this->taskLinks
                    ->map(function (OutboundWaveTask $link) use ($request): array {
                        $task = $link->task;

                        return [
                            'id' => $link->id,
                            'outbound_task_id' => $link->outbound_task_id,
                            'planned_quantity' => $link->planned_quantity,
                            'priority' => $link->priority,
                            'task' => $task === null ? null : [
                                'id' => $task->id,
                                'task_no' => $task->task_no,
                                'status' => $task->status->value,
                                'status_label' => $task->status->label(),
                                'warehouse_id' => $task->warehouse_id,
                                'document_id' => $task->document_id,
                                'document_line_id' => $task->document_line_id,
                                'stock_reservation_id' => $task->stock_reservation_id,
                                'item_id' => $task->item_id,
                                'lot_id' => $task->lot_id,
                                'location_id' => $task->location_id,
                                'priority' => $task->priority,
                                'planned_quantity' => $task->planned_quantity,
                                'document' => $task->relationLoaded('document') && $task->document !== null ? [
                                    'id' => $task->document->id,
                                    'doc_no' => $task->document->doc_no,
                                    'biz_type' => $task->document->biz_type?->value,
                                    'status' => $task->document->status->value,
                                    'partner_id' => $task->document->partner_id,
                                ] : null,
                                'item' => $task->relationLoaded('item') && $task->item !== null
                                    ? ItemResource::make($task->item)->resolve($request)
                                    : null,
                                'lot' => $task->relationLoaded('lot') && $task->lot !== null ? [
                                    'id' => $task->lot->id,
                                    'lot_no' => $task->lot->lot_no,
                                    'expiry_date' => $task->lot->expiry_date?->toDateString(),
                                ] : null,
                                'location' => $task->relationLoaded('location') && $task->location !== null ? [
                                    'id' => $task->location->id,
                                    'code' => $task->location->code,
                                    'zone_code' => $task->location->relationLoaded('zone') ? $task->location->zone?->code : null,
                                ] : null,
                            ],
                        ];
                    })
                    ->all(),
            ),
            'decisions' => $this->whenLoaded(
                'decisions',
                fn (): array => $this->decisions
                    ->map(fn (OutboundWaveDecision $decision): array => OutboundWaveDecisionResource::make($decision)->resolve($request))
                    ->all(),
            ),
        ];
    }
}
