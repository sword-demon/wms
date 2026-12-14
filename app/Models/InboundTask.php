<?php

namespace App\Models;

use App\Enums\InboundTaskOrigin;
use App\Enums\InboundTaskStatus;
use Database\Factories\InboundTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 入库作业任务：保留来源单据/明细与计划、完成、取消、剩余数量。
 *
 * @property int $id
 * @property string $task_no
 * @property int $warehouse_id
 * @property InboundTaskStatus $status
 * @property int $rule_version_id
 * @property int|null $strategy_version_id
 * @property InboundTaskOrigin $origin
 * @property string $group_key
 * @property array<string, mixed> $grouping
 * @property string|null $idempotency_key
 * @property string $planned_quantity
 * @property string $completed_quantity
 * @property string $cancelled_quantity
 * @property string $remaining_quantity
 * @property int|null $assigned_to
 * @property int|null $assigned_by
 * @property Carbon|null $assigned_at
 * @property Carbon|null $completed_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property string|null $remark
 * @property int $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'task_no',
    'warehouse_id',
    'status',
    'rule_version_id',
    'strategy_version_id',
    'origin',
    'group_key',
    'grouping',
    'idempotency_key',
    'planned_quantity',
    'completed_quantity',
    'cancelled_quantity',
    'remaining_quantity',
    'assigned_to',
    'assigned_by',
    'assigned_at',
    'completed_at',
    'cancelled_by',
    'cancelled_at',
    'cancel_reason',
    'remark',
    'created_by',
])]
class InboundTask extends Model
{
    /** @use HasFactory<InboundTaskFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InboundTaskStatus::class,
            'origin' => InboundTaskOrigin::class,
            'grouping' => 'array',
            'planned_quantity' => 'decimal:3',
            'completed_quantity' => 'decimal:3',
            'cancelled_quantity' => 'decimal:3',
            'remaining_quantity' => 'decimal:3',
            'assigned_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<InboundTaskRuleVersion, $this> */
    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(InboundTaskRuleVersion::class, 'rule_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<InboundTaskSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(InboundTaskSource::class)->orderBy('id');
    }

    /** @return HasMany<InboundTaskEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(InboundTaskEvent::class)->orderBy('id');
    }

    /** @return HasMany<InboundTaskManualItem, $this> */
    public function manualItems(): HasMany
    {
        return $this->hasMany(InboundTaskManualItem::class);
    }
}
