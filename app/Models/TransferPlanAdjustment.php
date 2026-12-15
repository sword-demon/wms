<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use Database\Factories\TransferPlanAdjustmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 跨仓计划人工调整记录：保留调整前/后完整方案与原因，只追加。
 *
 * @property int $id
 * @property int $transfer_plan_id
 * @property int $actor_id
 * @property array<string, mixed> $original_result
 * @property array<string, mixed> $adjusted_result
 * @property string $reason
 * @property Carbon $created_at
 */
#[Fillable([
    'transfer_plan_id',
    'actor_id',
    'original_result',
    'adjusted_result',
    'reason',
    'created_at',
])]
class TransferPlanAdjustment extends Model
{
    /** @use HasFactory<TransferPlanAdjustmentFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new BusinessRuleException('跨仓计划人工调整记录不可修改');
        });

        static::deleting(function (): void {
            throw new BusinessRuleException('跨仓计划人工调整记录不可删除');
        });
    }

    protected function casts(): array
    {
        return [
            'original_result' => 'array',
            'adjusted_result' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TransferPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TransferPlan::class, 'transfer_plan_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
