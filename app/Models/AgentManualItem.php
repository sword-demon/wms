<?php

namespace App\Models;

use Database\Factories\AgentManualItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Agent 自动化失败/耗尽后的人工处理项；可由有权限的人工处理并留痕。
 *
 * @property int $id
 * @property int|null $agent_command_id
 * @property int|null $agent_decision_id
 * @property string $dedupe_key
 * @property int|null $agent_id
 * @property int|null $triggered_by
 * @property int|null $warehouse_id
 * @property string $action
 * @property string $status
 * @property int $attempts
 * @property string|null $error_code
 * @property string|null $last_error
 * @property array<string, mixed>|null $context
 * @property string|null $resolution_note
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 */
#[Fillable([
    'agent_command_id',
    'agent_decision_id',
    'dedupe_key',
    'agent_id',
    'triggered_by',
    'warehouse_id',
    'action',
    'status',
    'attempts',
    'error_code',
    'last_error',
    'context',
    'resolution_note',
    'resolved_by',
    'resolved_at',
])]
class AgentManualItem extends Model
{
    /** @use HasFactory<AgentManualItemFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'context' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AgentCommand, $this> */
    public function command(): BelongsTo
    {
        return $this->belongsTo(AgentCommand::class, 'agent_command_id');
    }

    /** @return BelongsTo<AgentDecision, $this> */
    public function decision(): BelongsTo
    {
        return $this->belongsTo(AgentDecision::class, 'agent_decision_id');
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

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
