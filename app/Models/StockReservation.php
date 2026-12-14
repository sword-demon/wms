<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $document_id
 * @property int $document_line_id
 * @property int $warehouse_id
 * @property int $location_id
 * @property int $item_id
 * @property int $lot_id
 * @property string $quantity
 * @property string $idempotency_key
 * @property string $status
 * @property int $created_by
 * @property Carbon $expires_at
 * @property Carbon|null $resolved_at
 */
#[Fillable([
    'document_id',
    'document_line_id',
    'warehouse_id',
    'location_id',
    'item_id',
    'lot_id',
    'quantity',
    'idempotency_key',
    'status',
    'created_by',
    'expires_at',
    'resolved_at',
])]
class StockReservation extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'expires_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<DocumentLine, $this> */
    public function documentLine(): BelongsTo
    {
        return $this->belongsTo(DocumentLine::class);
    }
}
