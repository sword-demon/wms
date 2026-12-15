<?php

namespace App\Http\Resources;

use App\Models\AgentCommand;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentCommand
 */
class AgentCommandResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'agent_id' => $this->agent_id,
            'triggered_by' => $this->triggered_by,
            'action' => $this->action->value,
            'action_label' => $this->action->label(),
            'warehouse_id' => $this->warehouse_id,
            'payload' => $this->payload,
            'quantity' => $this->quantity,
            'idempotency_key' => $this->idempotency_key,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'attempts' => $this->attempts,
            'max_attempts' => $this->max_attempts,
            'authorization_snapshot' => $this->authorization_snapshot,
            'result' => $this->result,
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'started_at' => $this->started_at?->toIso8601String(),
            'last_attempt_at' => $this->last_attempt_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'agent' => $this->whenLoaded('agent', fn (): array => [
                'id' => $this->agent->id,
                'name' => $this->agent->name,
                'is_agent' => $this->agent->is_agent,
            ]),
            'trigger' => $this->whenLoaded('triggeredBy', fn (): ?array => $this->triggeredBy === null ? null : [
                'id' => $this->triggeredBy->id,
                'name' => $this->triggeredBy->name,
            ]),
            'warehouse' => WarehouseResource::make($this->whenLoaded('warehouse')),
            'manual_item' => AgentManualItemResource::make($this->whenLoaded('latestManualItem')),
        ];
    }
}
