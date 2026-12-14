<?php

namespace App\Http\Resources;

use App\Enums\AgentDecisionStatus;
use App\Models\AgentDecision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentDecision
 */
class AgentDecisionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status->value;
        $result = $this->suggestion !== null
            ? $this->suggestion
            : ($this->status === AgentDecisionStatus::Fallback ? $this->baseline : null);

        return [
            'id' => $this->id,
            'scenario' => $this->scenario->value,
            'scenario_label' => $this->scenario->label(),
            'warehouse_id' => $this->warehouse_id,
            'triggered_by' => $this->triggered_by,
            'agent_id' => $this->agent_id,
            'idempotency_key' => $this->idempotency_key,
            'status' => $status,
            'status_label' => $this->status->label(),
            'prompt_version' => $this->prompt_version,
            'provider' => $this->provider,
            'model' => $this->model,
            'strategy_version_id' => $this->strategy_version_id,
            'context_hash' => $this->context_hash,
            'parameters' => $this->parameters,
            'context_summary' => $this->context_summary,
            'baseline' => $this->baseline,
            'suggestion' => $this->suggestion,
            'result' => $result,
            'override' => $this->override,
            'overridden_by' => $this->overridden_by,
            'overridden_at' => $this->overridden_at?->toIso8601String(),
            'attempts' => $this->attempts,
            'duration_ms' => $this->duration_ms,
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'validation_errors' => $this->validation_errors,
            'tool_calls' => $this->tool_calls ?? [],
            'usage' => $this->usage,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'warehouse' => WarehouseResource::make($this->whenLoaded('warehouse')),
            'trigger' => $this->whenLoaded('triggeredBy', fn (): array => [
                'id' => $this->triggeredBy->id,
                'name' => $this->triggeredBy->name,
            ]),
            'agent' => $this->whenLoaded('agent', fn (): ?array => $this->agent === null ? null : [
                'id' => $this->agent->id,
                'name' => $this->agent->name,
                'is_agent' => $this->agent->is_agent,
            ]),
            'strategy_version' => $this->whenLoaded('strategyVersion', fn (): ?array => $this->strategyVersion === null ? null : [
                'id' => $this->strategyVersion->id,
                'strategy_type' => $this->strategyVersion->strategy_type->value,
                'version' => $this->strategyVersion->version,
                'status' => $this->strategyVersion->status->value,
            ]),
            'overridden_by_user' => $this->whenLoaded('overriddenBy', fn (): ?array => $this->overriddenBy === null ? null : [
                'id' => $this->overriddenBy->id,
                'name' => $this->overriddenBy->name,
            ]),
        ];
    }
}
