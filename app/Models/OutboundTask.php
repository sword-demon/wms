<?php

namespace App\Models;

use App\Enums\OutboundTaskStatus;
use Database\Factories\OutboundTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 出库作业任务：一条来自出库单明细及其活动预占的待执行工作。
 *
 * @property int $id
 * @property string $task_no
 * @property int $warehouse_id
 * @property int $document_id
 * @property int|null $document_line_id
 * @property int|null $stock_reservation_id
 * @property int $item_id
 * @property int $lot_id
 * @property int $location_id
 * @property int $priority
 * @property string $planned_quantity
 * @property OutboundTaskStatus $status
 * @property int|null $current_wave_id
 * @property string|null $idempotency_key
 * @property int $created_by
 */
#[Fillable([
    'task_no',
    'warehouse_id',
    'document_id',
    'document_line_id',
    'stock_reservation_id',
    'item_id',
    'lot_id',
    'location_id',
    'priority',
    'planned_quantity',
    'status',
    'current_wave_id',
    'idempotency_key',
    'created_by',
])]
class OutboundTask extends Model
{
    /** @use HasFactory<OutboundTaskFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'planned_quantity' => 'decimal:3',
            'status' => OutboundTaskStatus::class,
        ];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<DocumentLine, $this> */
    public function documentLine(): BelongsTo
    {
        return $this->belongsTo(DocumentLine::class);
    }

    /** @return BelongsTo<StockReservation, $this> */
    public function reservation(): BelongsTo
    {
        return $this->belongsTo(StockReservation::class, 'stock_reservation_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<OutboundWave, $this> */
    public function currentWave(): BelongsTo
    {
        return $this->belongsTo(OutboundWave::class, 'current_wave_id');
    }

    /** @return HasMany<OutboundWaveTask, $this> */
    public function waveLinks(): HasMany
    {
        return $this->hasMany(OutboundWaveTask::class, 'outbound_task_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
