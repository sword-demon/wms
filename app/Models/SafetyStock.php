<?php

namespace App\Models;

use Database\Factories\SafetyStockFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 仓库 + 商品安全库存。
 *
 * @property int $id
 * @property int $warehouse_id
 * @property int $item_id
 * @property string $quantity
 */
#[Fillable(['warehouse_id', 'item_id', 'quantity'])]
class SafetyStock extends Model
{
    /** @use HasFactory<SafetyStockFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }
}
