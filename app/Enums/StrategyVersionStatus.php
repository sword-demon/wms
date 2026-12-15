<?php

namespace App\Enums;

enum StrategyVersionStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Disabled = 'disabled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => '草稿',
            self::Published => '已发布',
            self::Disabled => '已停用',
        };
    }
}
