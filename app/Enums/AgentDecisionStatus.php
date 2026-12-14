<?php

namespace App\Enums;

enum AgentDecisionStatus: string
{
    case Processing = 'processing';
    case Completed = 'completed';
    case Fallback = 'fallback';
    case Manual = 'manual';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Processing => '处理中',
            self::Completed => '模型建议已校验',
            self::Fallback => '已回退规则基线',
            self::Manual => '转人工处理',
            self::Failed => '执行失败',
        };
    }
}
