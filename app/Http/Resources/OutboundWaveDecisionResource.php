<?php

namespace App\Http\Resources;

use App\Models\OutboundWaveDecision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutboundWaveDecision
 */
class OutboundWaveDecisionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'outbound_wave_id' => $this->outbound_wave_id,
            'actor_id' => $this->actor_id,
            'decision_type' => $this->decision_type->value,
            'decision_type_label' => $this->decision_type->label(),
            'recommended' => $this->recommended,
            'selected' => $this->selected,
            'override_reason' => $this->override_reason,
            'created_at' => $this->created_at->toIso8601String(),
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
