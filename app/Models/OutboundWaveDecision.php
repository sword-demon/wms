<?php

namespace App\Models;

use App\Enums\OutboundWaveDecisionType;
use App\Exceptions\BusinessRuleException;
use Database\Factories\OutboundWaveDecisionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 波次拣货顺序/批次顺序人工覆盖记录；保留原建议与最终选择。
 *
 * @property int $id
 * @property int $outbound_wave_id
 * @property int $actor_id
 * @property OutboundWaveDecisionType $decision_type
 * @property array<string, mixed> $recommended
 * @property array<string, mixed> $selected
 * @property string $override_reason
 * @property Carbon $created_at
 */
#[Fillable([
    'outbound_wave_id',
    'actor_id',
    'decision_type',
    'recommended',
    'selected',
    'override_reason',
    'created_at',
])]
class OutboundWaveDecision extends Model
{
    /** @use HasFactory<OutboundWaveDecisionFactory> */
    use HasFactory;

    public $timestamps = false;

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new BusinessRuleException('波次人工覆盖记录不可修改');
        });

        static::deleting(function (): void {
            throw new BusinessRuleException('波次人工覆盖记录不可删除');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'decision_type' => OutboundWaveDecisionType::class,
            'recommended' => 'array',
            'selected' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<OutboundWave, $this> */
    public function wave(): BelongsTo
    {
        return $this->belongsTo(OutboundWave::class, 'outbound_wave_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
