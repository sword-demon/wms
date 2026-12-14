<?php

namespace App\Models;

use Database\Factories\TransferRouteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 跨仓调拨路线与已配置的距离/单位成本。
 *
 * @property int $id
 * @property int $source_warehouse_id
 * @property int $target_warehouse_id
 * @property string $distance_km
 * @property string $cost_per_unit
 * @property bool $is_active
 */
#[Fillable([
    'source_warehouse_id',
    'target_warehouse_id',
    'distance_km',
    'cost_per_unit',
    'is_active',
])]
class TransferRoute extends Model
{
    /** @use HasFactory<TransferRouteFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'distance_km' => 'decimal:3',
            'cost_per_unit' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function targetWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'target_warehouse_id');
    }
}
