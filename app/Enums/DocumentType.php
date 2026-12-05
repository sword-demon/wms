<?php

namespace App\Enums;

enum DocumentType: string
{
    case Inbound = 'inbound';
    case Outbound = 'outbound';
    case Move = 'move';
    case Transfer = 'transfer';
    case Stocktake = 'stocktake';

    public function label(): string
    {
        return match ($this) {
            self::Inbound => '入库单',
            self::Outbound => '出库单',
            self::Move => '移库单',
            self::Transfer => '调拨单',
            self::Stocktake => '盘点单',
        };
    }

    /**
     * 单据编号前缀。
     */
    public function numberPrefix(): string
    {
        return match ($this) {
            self::Inbound => 'IN',
            self::Outbound => 'OUT',
            self::Move => 'MV',
            self::Transfer => 'TR',
            self::Stocktake => 'PD',
        };
    }
}
