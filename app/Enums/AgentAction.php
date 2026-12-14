<?php

namespace App\Enums;

enum AgentAction: string
{
    case CreateTransfer = 'create_transfer';

    public function label(): string
    {
        return match ($this) {
            self::CreateTransfer => '创建调拨单',
        };
    }
}
