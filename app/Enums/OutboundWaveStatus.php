<?php

namespace App\Enums;

enum OutboundWaveStatus: string
{
    case Planned = 'planned';
    case Released = 'released';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Planned => '已计划',
            self::Released => '已释放',
            self::Cancelled => '已取消',
        };
    }

    public function isActive(): bool
    {
        return $this !== self::Cancelled;
    }
}
