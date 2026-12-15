<?php

namespace App\Models;

use Database\Factories\OutboundTaskManualItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 出库任务异常/发货失败后的人工处理队列条目。
 *
 * @property int $id
 * @property string $command
 * @property string $dedupe_key
 * @property int|null $outbound_task_id
 * @property int|null $warehouse_id
 * @property int|null $actor_id
 * @property string $status
 * @property int $attempts
 * @property string $error
 * @property array<string, mixed>|null $context
 * @property string|null $resolution_note
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 */
#[Fillable([
    'command',
    'dedupe_key',
    'outbound_task_id',
    'warehouse_id',
    'actor_id',
    'status',
    'attempts',
    'error',
    'context',
    'resolution_note',
    'resolved_by',
    'resolved_at',
])]
class OutboundTaskManualItem extends Model
{
    /** @use HasFactory<OutboundTaskManualItemFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'context' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<OutboundTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(OutboundTask::class, 'outbound_task_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
