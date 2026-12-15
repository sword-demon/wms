<?php

namespace App\Models;

use App\Exceptions\BusinessRuleException;
use Database\Factories\OutboundWaveRuleVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 出库波次规则版本；发布后规则内容不可修改。
 *
 * @property int $id
 * @property string $strategy
 * @property int $version
 * @property string $status
 * @property array<string, mixed> $rules
 * @property string|null $note
 * @property int $created_by
 * @property int|null $published_by
 * @property Carbon|null $published_at
 * @property Carbon|null $retired_at
 */
#[Fillable([
    'strategy',
    'version',
    'status',
    'rules',
    'note',
    'created_by',
    'published_by',
    'published_at',
    'retired_at',
])]
class OutboundWaveRuleVersion extends Model
{
    /** @use HasFactory<OutboundWaveRuleVersionFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $rule): void {
            if ($rule->isDirty(['strategy', 'version', 'rules', 'created_by', 'published_by', 'published_at'])) {
                throw new BusinessRuleException('已发布的波次规则版本内容不可修改');
            }
        });

        static::deleting(function (): void {
            throw new BusinessRuleException('已发布的波次规则版本不可删除');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'rules' => 'array',
            'published_at' => 'datetime',
            'retired_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
