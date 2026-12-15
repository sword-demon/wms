<?php

namespace App\Models;

use Database\Factories\AgentAuthorizationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Agent 按仓库/动作/最大数量阈值获得的显式执行授权；可撤销。
 *
 * @property int $id
 * @property int $user_id
 * @property int $warehouse_id
 * @property string $action
 * @property string|null $max_quantity
 * @property bool $is_active
 * @property int|null $granted_by
 * @property int|null $revoked_by
 * @property Carbon|null $revoked_at
 */
#[Fillable([
    'user_id',
    'warehouse_id',
    'action',
    'max_quantity',
    'is_active',
    'granted_by',
    'revoked_by',
    'revoked_at',
])]
class AgentAuthorization extends Model
{
    /** @use HasFactory<AgentAuthorizationFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'max_quantity' => 'decimal:3',
            'is_active' => 'boolean',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }
}
