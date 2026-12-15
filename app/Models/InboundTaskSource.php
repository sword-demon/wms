<?php

namespace App\Models;

use Database\Factories\InboundTaskSourceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 任务对来源入库单明细的数量分配；拆分到多个任务时逐条保留数量。
 *
 * @property int $id
 * @property int $inbound_task_id
 * @property int $document_id
 * @property int $document_line_id
 * @property int $warehouse_id
 * @property int $item_id
 * @property int $lot_id
 * @property int $location_id
 * @property string $planned_quantity
 * @property string $completed_quantity
 * @property string $cancelled_quantity
 * @property string $remaining_quantity
 */
#[Fillable([
    'inbound_task_id',
    'document_id',
    'document_line_id',
    'warehouse_id',
    'item_id',
    'lot_id',
    'location_id',
    'planned_quantity',
    'completed_quantity',
    'cancelled_quantity',
    'remaining_quantity',
])]
class InboundTaskSource extends Model
{
    /** @use HasFactory<InboundTaskSourceFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'planned_quantity' => 'decimal:3',
            'completed_quantity' => 'decimal:3',
            'cancelled_quantity' => 'decimal:3',
            'remaining_quantity' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<InboundTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(InboundTask::class, 'inbound_task_id');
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
}
