<?php

namespace App\Enums;

enum OutboundTaskStatus: string
{
    case Pending = 'pending';
    case Waved = 'waved';
    case Released = 'released';
    case InProgress = 'in_progress';
    case PartiallyPicked = 'partially_picked';
    case PendingReview = 'pending_review';
    case Reviewed = 'reviewed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Exception = 'exception';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '待规划',
            self::Waved => '已入波次',
            self::Released => '已释放',
            self::InProgress => '执行中',
            self::PartiallyPicked => '部分完成',
            self::PendingReview => '待复核',
            self::Reviewed => '已复核待发货',
            self::Completed => '已完成',
            self::Cancelled => '已取消',
            self::Exception => '异常',
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Completed || $this === self::Cancelled;
    }
}
