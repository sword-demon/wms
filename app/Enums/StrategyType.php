<?php

namespace App\Enums;

enum StrategyType: string
{
    case Recommendation = 'recommendation';
    case InboundAggregation = 'inbound_aggregation';
    case OutboundWave = 'outbound_wave';
    case CrossWarehousePlanning = 'cross_warehouse_planning';

    public function label(): string
    {
        return match ($this) {
            self::Recommendation => '库位与批次推荐',
            self::InboundAggregation => '入库任务聚合',
            self::OutboundWave => '出库波次规划',
            self::CrossWarehousePlanning => '跨仓调度规划',
        };
    }
}
