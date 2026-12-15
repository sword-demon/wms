<?php

namespace App\Http\Resources;

use App\Models\TransferPlanPolicyVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TransferPlanPolicyVersion
 */
class TransferPlanPolicyVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'strategy' => $this->strategy,
            'version' => $this->version,
            'status' => $this->status,
            'rules' => $this->rules,
            'note' => $this->note,
            'created_by' => $this->created_by,
            'published_by' => $this->published_by,
            'published_at' => $this->published_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
