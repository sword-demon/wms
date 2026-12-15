<?php

namespace App\Http\Resources;

use App\Models\OutboundTaskManualItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutboundTaskManualItem
 */
class OutboundTaskManualItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'command' => $this->command,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'error' => $this->error,
            'context' => $this->context,
            'outbound_task_id' => $this->outbound_task_id,
            'warehouse_id' => $this->warehouse_id,
            'actor_id' => $this->actor_id,
            'resolution_note' => $this->resolution_note,
            'resolved_by' => $this->resolved_by,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'task' => $this->whenLoaded(
                'task',
                fn (): ?array => $this->task === null ? null : [
                    'id' => $this->task->id,
                    'task_no' => $this->task->task_no,
                    'status' => $this->task->status->value,
                ],
            ),
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): ?array => $this->warehouse === null ? null : [
                    'id' => $this->warehouse->id,
                    'code' => $this->warehouse->code,
                    'name' => $this->warehouse->name,
                ],
            ),
            'actor' => $this->whenLoaded(
                'actor',
                fn (): ?array => $this->actor === null ? null : [
                    'id' => $this->actor->id,
                    'name' => $this->actor->name,
                ],
            ),
        ];
    }
}
