<?php

namespace App\Enums;

enum InboundTaskStatus: string
{
    case Pending = 'pending';
    case Assigned = 'assigned';
    case PartiallyCompleted = 'partially_completed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '待分配',
            self::Assigned => '已分配',
            self::PartiallyCompleted => '部分完成',
            self::Completed => '已完成',
            self::Cancelled => '已取消',
        };
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Pending, self::Assigned, self::PartiallyCompleted], true);
    }

    /**
     * 仍在处理中、会占用来源数量的状态值。
     *
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->isActive()),
        ));
    }
}
