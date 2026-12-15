<?php

namespace App\Models;

use App\Enums\AgentAction;
use App\Enums\AgentCommandStatus;
use Database\Factories\AgentCommandFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Agent 授权执行命令：保存触发主体/Agent、动作、仓库、数量、幂等键、授权快照、
 * 结果/错误、尝试次数与人工处理入口。所有副作用通过既有业务服务执行。
 *
 * @property int $id
 * @property int $agent_id
 * @property int|null $triggered_by
 * @property AgentAction $action
 * @property int $warehouse_id
 * @property array<string, mixed> $payload
 * @property string|null $quantity
 * @property string $idempotency_key
 * @property string $request_hash
 * @property AgentCommandStatus $status
 * @property int $attempts
 * @property int $max_attempts
 * @property array<string, mixed>|null $authorization_snapshot
 * @property array<string, mixed>|null $result
 * @property string|null $error_code
 * @property string|null $error_message
 * @property Carbon|null $started_at
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $finished_at
 */
#[Fillable([
    'agent_id',
    'triggered_by',
    'action',
    'warehouse_id',
    'payload',
    'quantity',
    'idempotency_key',
    'request_hash',
    'status',
    'attempts',
    'max_attempts',
    'authorization_snapshot',
    'result',
    'error_code',
    'error_message',
    'started_at',
    'last_attempt_at',
    'finished_at',
])]
class AgentCommand extends Model
{
    /** @use HasFactory<AgentCommandFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'action' => AgentAction::class,
            'status' => AgentCommandStatus::class,
            'payload' => 'array',
            'authorization_snapshot' => 'array',
            'result' => 'array',
            'quantity' => 'decimal:3',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'started_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /** @return BelongsTo<User, $this> */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return HasMany<AgentManualItem, $this> */
    public function manualItems(): HasMany
    {
        return $this->hasMany(AgentManualItem::class);
    }

    /** @return HasOne<AgentManualItem, $this> */
    public function latestManualItem(): HasOne
    {
        return $this->hasOne(AgentManualItem::class)->ofMany('id', 'max');
    }
}
