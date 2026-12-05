<?php

namespace App\Enums;

/**
 * 盘点范围：决定创建盘点单时快照抓取哪些库存余额。
 */
enum StocktakeScope: string
{
    case Warehouse = 'warehouse';
    case Zone = 'zone';
    case Location = 'location';
    case Item = 'item';
    case Moved = 'moved';

    public function label(): string
    {
        return match ($this) {
            self::Warehouse => '全仓',
            self::Zone => '按库区',
            self::Location => '按库位',
            self::Item => '按商品',
            self::Moved => '动碰盘点',
        };
    }

    /**
     * 范围载荷里承载 id 列表的字段名；全仓与动碰没有 id 列表。
     */
    public function payloadKey(): ?string
    {
        return match ($this) {
            self::Zone => 'zone_ids',
            self::Location => 'location_ids',
            self::Item => 'item_ids',
            self::Warehouse, self::Moved => null,
        };
    }
}
