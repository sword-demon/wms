<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $remember_token
 * @property int|null $role_id
 * @property bool $is_active
 * @property bool $is_agent
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'role_id', 'is_active', 'is_agent'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_agent' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsToMany<Warehouse, $this>
     */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'user_warehouse');
    }

    /**
     * 超级管理员内置、不可修改，且绕过仓库授权。
     */
    public function isSuperAdmin(): bool
    {
        return $this->role?->is_super === true;
    }

    public function hasPermission(string $code): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($this->role === null) {
            return false;
        }

        return in_array($code, $this->role->permissionCodes(), true);
    }

    /**
     * 用户可操作的仓库 ID 列表；超级管理员返回 null，表示不限制。
     *
     * @return list<int>|null
     */
    public function allowedWarehouseIds(): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        $ids = $this->warehouses()->pluck('warehouses.id')->all();

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $ids));
    }

    public function canAccessWarehouse(int $warehouseId): bool
    {
        $allowed = $this->allowedWarehouseIds();

        return $allowed === null || in_array($warehouseId, $allowed, true);
    }
}
