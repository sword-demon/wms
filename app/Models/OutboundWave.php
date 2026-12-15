<?php

namespace App\Models;

use App\Enums\OutboundWaveStatus;
use App\Enums\PickingStrategy;
use Database\Factories\OutboundWaveFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * 出库波次：同一仓库内按已发布规则聚合的出库任务集合。
 *
 * @property int $id
 * @property string $wave_no
 * @property int $warehouse_id
 * @property OutboundWaveStatus $status
 * @property int $rule_version_id
 * @property int|null $strategy_version_id
 * @property int|null $requested_rule_version_id
 * @property PickingStrategy $picking_strategy
 * @property string $request_hash
 * @property string|null $idempotency_key
 * @property int $task_count
 * @property string $planned_quantity
 * @property string|null $remark
 * @property array<string, mixed>|null $release_snapshot
 * @property int $created_by
 * @property int|null $released_by
 * @property Carbon|null $released_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 */
#[Fillable([
    'wave_no',
    'warehouse_id',
    'status',
    'rule_version_id',
    'strategy_version_id',
    'requested_rule_version_id',
    'picking_strategy',
    'request_hash',
    'idempotency_key',
    'task_count',
    'planned_quantity',
    'remark',
    'release_snapshot',
    'created_by',
    'released_by',
    'released_at',
    'cancelled_by',
    'cancelled_at',
    'cancel_reason',
])]
class OutboundWave extends Model
{
    /** @use HasFactory<OutboundWaveFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OutboundWaveStatus::class,
            'picking_strategy' => PickingStrategy::class,
            'task_count' => 'integer',
            'planned_quantity' => 'decimal:3',
            'release_snapshot' => 'array',
            'released_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<OutboundWaveRuleVersion, $this> */
    public function ruleVersion(): BelongsTo
    {
        return $this->belongsTo(OutboundWaveRuleVersion::class, 'rule_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function releaser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return HasMany<OutboundWaveTask, $this> */
    public function taskLinks(): HasMany
    {
        return $this->hasMany(OutboundWaveTask::class)->orderBy('id');
    }

    /** @return BelongsToMany<OutboundTask, $this> */
    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(OutboundTask::class, 'outbound_wave_tasks', 'outbound_wave_id', 'outbound_task_id')
            ->withPivot(['id', 'planned_quantity', 'priority'])
            ->withTimestamps()
            ->orderBy('outbound_wave_tasks.id');
    }

    /** @return HasMany<OutboundWaveDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(OutboundWaveDecision::class)->orderBy('created_at')->orderBy('id');
    }
}
