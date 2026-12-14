<?php

namespace App\Http\Resources;

use App\Models\AgentAuthorization;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AgentAuthorization
 */
class AgentAuthorizationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'warehouse_id' => $this->warehouse_id,
            'action' => $this->action,
            'max_quantity' => $this->max_quantity,
            'is_active' => $this->is_active,
            'granted_by' => $this->granted_by,
            'revoked_by' => $this->revoked_by,
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'user' => $this->whenLoaded('user', fn (): array => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'is_agent' => $this->user->is_agent,
            ]),
            'warehouse' => WarehouseResource::make($this->whenLoaded('warehouse')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
