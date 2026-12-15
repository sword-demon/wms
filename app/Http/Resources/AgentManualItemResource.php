<?php

namespace App\Http\Resources;

use App\Enums\AgentAction;
use App\Models\AgentManualItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentManualItem
 */
class AgentManualItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $action = AgentAction::tryFrom($this->action);

        return [
            'id' => $this->id,
            'agent_command_id' => $this->agent_command_id,
            'agent_decision_id' => $this->agent_decision_id,
            'agent_id' => $this->agent_id,
            'triggered_by' => $this->triggered_by,
            'warehouse_id' => $this->warehouse_id,
            'action' => $this->action,
            'action_label' => $action?->label() ?? $this->action,
            'status' => $this->status,
            'attempts' => $this->attempts,
            'error_code' => $this->error_code,
            'last_error' => $this->last_error,
            'context' => $this->context,
            'resolution_note' => $this->resolution_note,
            'resolved_by' => $this->resolved_by,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'command' => $this->whenLoaded('command', fn (): ?array => $this->command === null ? null : [
                'id' => $this->command->id,
                'action' => $this->command->action->value,
                'status' => $this->command->status->value,
                'attempts' => $this->command->attempts,
                'max_attempts' => $this->command->max_attempts,
                'payload' => $this->command->payload,
                'result' => $this->command->result,
                'error_code' => $this->command->error_code,
                'error_message' => $this->command->error_message,
            ]),
            'decision' => $this->whenLoaded('decision', fn (): ?array => $this->decision === null ? null : [
                'id' => $this->decision->id,
                'scenario' => $this->decision->scenario->value,
                'status' => $this->decision->status->value,
                'model' => $this->decision->model,
                'prompt_version' => $this->decision->prompt_version,
                'strategy_version_id' => $this->decision->strategy_version_id,
                'parameters' => $this->decision->parameters,
                'error_code' => $this->decision->error_code,
                'error_message' => $this->decision->error_message,
            ]),
            'agent' => $this->whenLoaded('agent', fn (): ?array => $this->agent === null ? null : [
                'id' => $this->agent->id,
                'name' => $this->agent->name,
                'is_agent' => $this->agent->is_agent,
            ]),
            'trigger' => $this->whenLoaded('triggeredBy', fn (): ?array => $this->triggeredBy === null ? null : [
                'id' => $this->triggeredBy->id,
                'name' => $this->triggeredBy->name,
            ]),
            'warehouse' => WarehouseResource::make($this->whenLoaded('warehouse')),
            'resolver' => $this->whenLoaded('resolver', fn (): ?array => $this->resolver === null ? null : [
                'id' => $this->resolver->id,
                'name' => $this->resolver->name,
            ]),
        ];
    }
}
