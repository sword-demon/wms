<?php

namespace App\Enums;

enum TransferPlanStatus: string
{
    case Planned = 'planned';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Planned => '待确认',
            self::Confirmed => '已确认',
            self::Cancelled => '已取消',
        };
    }
}
