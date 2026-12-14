<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Models\Warehouse;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            'is_agent' => $this->is_agent,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'role' => $this->whenLoaded(
                'role',
                fn (): ?array => $this->role === null ? null : RoleResource::make($this->role)->resolve($request),
            ),
            'warehouses' => $this->whenLoaded(
                'warehouses',
                fn (): array => $this->warehouses
                    ->map(fn (Warehouse $warehouse): array => WarehouseResource::make($warehouse)->resolve($request))
                    ->all(),
            ),
            'permissions' => $this->when(
                $this->relationLoaded('role'),
                fn (): array => $this->isSuperAdmin()
                    ? Permissions::all()
                    : ($this->role?->permissionCodes() ?? []),
            ),
        ];
    }
}
