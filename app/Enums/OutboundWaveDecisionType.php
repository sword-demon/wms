<?php

namespace App\Enums;

enum OutboundWaveDecisionType: string
{
    case PickingOrder = 'picking_order';
    case Batch = 'batch';

    public function label(): string
    {
        return match ($this) {
            self::PickingOrder => '拣货顺序',
            self::Batch => '批次顺序',
        };
    }
}
