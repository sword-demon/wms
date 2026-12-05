<?php

namespace App\Enums;

enum DocumentStatus: string
{
    case Draft = 'draft';
    case Counting = 'counting';
    case Approved = 'approved';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Draft => '草稿',
            self::Counting => '录入中',
            self::Approved => '已审核',
            self::Voided => '已作废',
        };
    }

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Counting;
    }
}
