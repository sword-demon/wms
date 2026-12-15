<?php

namespace App\Models;

use App\Enums\AgentDecisionStatus;
use App\Enums\StrategyType;
use Database\Factories\AgentDecisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Agent 建议与决策审计：保存触发主体、仓库、模型/提示/策略版本、工具摘要、
 * 基线/模型结果、失败原因与人工覆盖。
 *
 * @property int $id
 * @property StrategyType $scenario
 * @property int $warehouse_id
 * @property int $triggered_by
 * @property int|null $agent_id
 * @property string|null $idempotency_key
 * @property string|null $request_hash
 * @property array<string, mixed>|null $parameters
 * @property array<string, mixed> $context_summary
 * @property string $context_hash
 * @property int|null $strategy_version_id
 * @property string $prompt_version
 * @property string|null $provider
 * @property string|null $model
 * @property AgentDecisionStatus $status
 * @property array<string, mixed>|null $baseline
 * @property array<string, mixed>|null $suggestion
 * @property array<string, mixed>|null $override
 * @property array<int, mixed>|null $validation_errors
 * @property array<int, mixed>|null $tool_calls
 * @property array<string, mixed>|null $usage
 * @property int $attempts
 * @property int|null $duration_ms
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int|null $overridden_by
 * @property Carbon|null $overridden_at
 */
#[Fillable([
    'scenario',
    'warehouse_id',
    'triggered_by',
    'agent_id',
    'idempotency_key',
    'request_hash',
    'parameters',
    'context_summary',
    'context_hash',
    'strategy_version_id',
    'prompt_version',
    'provider',
    'model',
    'status',
    'baseline',
    'suggestion',
    'override',
    'validation_errors',
    'tool_calls',
    'usage',
    'attempts',
    'duration_ms',
    'error_code',
    'error_message',
    'overridden_by',
    'overridden_at',
])]
class AgentDecision extends Model
{
    /** @use HasFactory<AgentDecisionFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'scenario' => StrategyType::class,
            'status' => AgentDecisionStatus::class,
            'parameters' => 'array',
            'context_summary' => 'array',
            'baseline' => 'array',
            'suggestion' => 'array',
            'override' => 'array',
            'validation_errors' => 'array',
            'tool_calls' => 'array',
            'usage' => 'array',
            'attempts' => 'integer',
            'duration_ms' => 'integer',
            'overridden_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /** @return BelongsTo<User, $this> */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /** @return BelongsTo<CustomStrategyVersion, $this> */
    public function strategyVersion(): BelongsTo
    {
        return $this->belongsTo(CustomStrategyVersion::class, 'strategy_version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function overriddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'overridden_by');
    }
}
