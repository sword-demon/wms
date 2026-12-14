<?php

namespace App\Enums;

enum OutboundTaskStatus: string
{
    case Pending = 'pending';
    case Waved = 'waved';
    case Released = 'released';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '待规划',
            self::Waved => '已入波次',
            self::Released => '已释放',
            self::Completed => '已完成',
            self::Cancelled => '已取消',
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::Cancelled;
    }
}
