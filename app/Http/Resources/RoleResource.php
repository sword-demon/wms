<?php

namespace App\Http\Resources;

use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'is_super' => $this->is_super,
            'permissions' => $this->whenLoaded(
                'permissions',
                fn (): array => $this->permissionCodes(),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
