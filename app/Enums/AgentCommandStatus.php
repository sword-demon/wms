<?php

namespace App\Enums;

enum AgentCommandStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '待执行',
            self::Processing => '执行中',
            self::Completed => '已完成',
            self::Manual => '已转人工',
        };
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Manual], true);
    }
}
