<?php

namespace App\Models;

use App\Enums\StrategyType;
use App\Enums\StrategyVersionStatus;
use App\Exceptions\BusinessRuleException;
use Database\Factories\CustomStrategyVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 受限声明式策略版本：草稿可编辑；已发布/已停用版本不可修改。
 *
 * @property int $id
 * @property StrategyType $strategy_type
 * @property int $version
 * @property StrategyVersionStatus $status
 * @property array<string, mixed> $rules
 * @property string|null $note
 * @property int $created_by
 * @property int|null $updated_by
 * @property int|null $published_by
 * @property Carbon|null $published_at
 * @property int|null $disabled_by
 * @property Carbon|null $disabled_at
 * @property int|null $previous_version_id
 * @property int|null $rollback_of_id
 * @property array<string, mixed>|null $diff
 */
#[Fillable([
    'strategy_type',
    'version',
    'status',
    'rules',
    'note',
    'created_by',
    'updated_by',
    'published_by',
    'published_at',
    'disabled_by',
    'disabled_at',
    'previous_version_id',
    'rollback_of_id',
    'diff',
])]
class CustomStrategyVersion extends Model
{
    /** @use HasFactory<CustomStrategyVersionFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            if ($version->isDirty(['strategy_type', 'version', 'created_by'])) {
                throw new BusinessRuleException('策略版本的类型、版本号与创建人不可修改');
            }

            $originalStatus = $version->getOriginal('status');
            $originalStatusValue = $originalStatus instanceof StrategyVersionStatus
                ? $originalStatus->value
                : (string) $originalStatus;

            if ($originalStatusValue !== StrategyVersionStatus::Draft->value
                && $version->isDirty([
                    'rules',
                    'note',
                    'published_by',
                    'published_at',
                    'previous_version_id',
                    'rollback_of_id',
                    'diff',
                ])) {
                throw new BusinessRuleException('已发布的策略版本内容不可修改');
            }
        });

        static::deleting(function (): void {
            throw new BusinessRuleException('策略版本不可删除');
        });
    }

    protected function casts(): array
    {
        return [
            'strategy_type' => StrategyType::class,
            'status' => StrategyVersionStatus::class,
            'version' => 'integer',
            'rules' => 'array',
            'diff' => 'array',
            'published_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    /** @return BelongsTo<User, $this> */
    public function disabler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disabled_by');
    }

    /** @return BelongsTo<CustomStrategyVersion, $this> */
    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_version_id');
    }

    /** @return BelongsTo<CustomStrategyVersion, $this> */
    public function rollbackOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rollback_of_id');
    }
}
