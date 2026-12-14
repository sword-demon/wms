<?php

namespace App\Models;

use App\Enums\OutboundTaskStatus;
use Database\Factories\OutboundTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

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
 * @property string $picked_quantity
 * @property string $short_quantity
 * @property string $cancelled_quantity
 * @property string $remaining_quantity
 * @property string|null $short_reason
 * @property OutboundTaskStatus $status
 * @property int|null $current_wave_id
 * @property int|null $claimed_by
 * @property Carbon|null $claimed_at
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property int|null $shipped_by
 * @property Carbon|null $shipped_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property string|null $exception_reason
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
    'picked_quantity',
    'short_quantity',
    'cancelled_quantity',
    'remaining_quantity',
    'short_reason',
    'status',
    'current_wave_id',
    'claimed_by',
    'claimed_at',
    'reviewed_by',
    'reviewed_at',
    'shipped_by',
    'shipped_at',
    'cancelled_by',
    'cancelled_at',
    'cancel_reason',
    'exception_reason',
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
            'picked_quantity' => 'decimal:3',
            'short_quantity' => 'decimal:3',
            'cancelled_quantity' => 'decimal:3',
            'remaining_quantity' => 'decimal:3',
            'status' => OutboundTaskStatus::class,
            'claimed_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'cancelled_at' => 'datetime',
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

    /** @return BelongsTo<User, $this> */
    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function shipper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return HasMany<OutboundWaveTask, $this> */
    public function waveLinks(): HasMany
    {
        return $this->hasMany(OutboundWaveTask::class, 'outbound_task_id');
    }

    /** @return HasMany<OutboundTaskEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OutboundTaskEvent::class)->orderBy('id');
    }

    /** @return HasMany<OutboundTaskManualItem, $this> */
    public function manualItems(): HasMany
    {
        return $this->hasMany(OutboundTaskManualItem::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
