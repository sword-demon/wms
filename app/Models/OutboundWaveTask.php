<?php

namespace App\Models;

use Database\Factories\OutboundWaveTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 波次与出库任务的关联快照；历史波次记录保留，不随取消删除。
 *
 * @property int $id
 * @property int $outbound_wave_id
 * @property int $outbound_task_id
 * @property string $planned_quantity
 * @property int $priority
 */
#[Fillable([
    'outbound_wave_id',
    'outbound_task_id',
    'planned_quantity',
    'priority',
])]
class OutboundWaveTask extends Model
{
    /** @use HasFactory<OutboundWaveTaskFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'planned_quantity' => 'decimal:3',
            'priority' => 'integer',
        ];
    }

    /** @return BelongsTo<OutboundWave, $this> */
    public function wave(): BelongsTo
    {
        return $this->belongsTo(OutboundWave::class, 'outbound_wave_id');
    }

    /** @return BelongsTo<OutboundTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(OutboundTask::class, 'outbound_task_id');
    }
}
