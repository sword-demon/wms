<?php

namespace App\Http\Resources;

use App\Models\TransferPlan;
use App\Models\TransferPlanAdjustment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TransferPlan
 */
class TransferPlanResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'plan_no' => $this->plan_no,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'policy_version_id' => $this->policy_version_id,
            'strategy_version_id' => $this->strategy_version_id,
            'idempotency_key' => $this->idempotency_key,
            'result' => $this->result,
            'original_result' => $this->original_result,
            'remark' => $this->remark,
            'created_by' => $this->created_by,
            'confirmed_by' => $this->confirmed_by,
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'policy_version' => TransferPlanPolicyVersionResource::make($this->whenLoaded('policyVersion')),
            'creator' => $this->whenLoaded('creator', fn (): array => [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ]),
            'confirmer' => $this->whenLoaded('confirmer', fn (): ?array => $this->confirmer === null ? null : [
                'id' => $this->confirmer->id,
                'name' => $this->confirmer->name,
            ]),
            'generated_documents' => DocumentResource::collection($this->whenLoaded('documents')),
            'adjustments' => $this->whenLoaded('adjustments', fn (): array => $this->adjustments
                ->map(fn (TransferPlanAdjustment $adjustment): array => [
                    'id' => $adjustment->id,
                    'actor_id' => $adjustment->actor_id,
                    'reason' => $adjustment->reason,
                    'original_result' => $adjustment->original_result,
                    'adjusted_result' => $adjustment->adjusted_result,
                    'created_at' => $adjustment->created_at->toIso8601String(),
                ])
                ->all()),
        ];
    }
}
