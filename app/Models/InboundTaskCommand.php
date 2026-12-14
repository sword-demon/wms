<?php

namespace App\Models;

use Database\Factories\InboundTaskCommandFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 入库任务命令幂等记录：重放同一命令时返回首次执行的结果。
 *
 * @property int $id
 * @property string $idempotency_key
 * @property string $command
 * @property int $actor_id
 * @property int|null $warehouse_id
 * @property int|null $requested_rule_version_id
 * @property int $resolved_rule_version_id
 * @property array<string, mixed> $result
 */
#[Fillable([
    'idempotency_key',
    'command',
    'actor_id',
    'warehouse_id',
    'requested_rule_version_id',
    'resolved_rule_version_id',
    'result',
])]
class InboundTaskCommand extends Model
{
    /** @use HasFactory<InboundTaskCommandFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'result' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
