<?php

namespace App\Enums;

enum InboundTaskOrigin: string
{
    case Aggregation = 'aggregation';
    case ExplicitSplit = 'explicit_split';

    public function label(): string
    {
        return match ($this) {
            self::Aggregation => '规则聚合',
            self::ExplicitSplit => '显式拆分',
        };
    }
}
