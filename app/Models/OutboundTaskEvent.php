<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use Database\Factories\OutboundTaskEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 出库任务执行历史：只追加，不随状态重算覆盖。
 *
 * @property int $id
 * @property int $outbound_task_id
 * @property string $event_type
 * @property string|null $quantity
 * @property int|null $actor_id
 * @property string $actor_type
 * @property string|null $idempotency_key
 * @property array<string, mixed>|null $payload
 * @property Carbon $created_at
 */
#[Fillable([
    'outbound_task_id',
    'event_type',
    'quantity',
    'actor_id',
    'actor_type',
    'idempotency_key',
    'payload',
    'created_at',
])]
class OutboundTaskEvent extends Model
{
    /** @use HasFactory<OutboundTaskEventFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new BusinessRuleException('出库任务执行历史不可修改');
        });

        static::deleting(function (): void {
            throw new BusinessRuleException('出库任务执行历史不可删除');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<OutboundTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(OutboundTask::class, 'outbound_task_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
