<?php

namespace App\Enums;

enum PickingStrategy: string
{
    case ByOrder = 'by_order';
    case Aggregate = 'aggregate';

    public function label(): string
    {
        return match ($this) {
            self::ByOrder => '按单拣货',
            self::Aggregate => '汇总拣货',
        };
    }

    public function applicability(): string
    {
        return match ($this) {
            self::ByOrder => '按来源出库单分组，不同出库单的任务不会合并。',
            self::Aggregate => '同一仓库内相同库位、商品与批次的任务合并为一条拣货行。',
        };
    }

    public function splitBoundary(): string
    {
        return match ($this) {
            self::ByOrder => '先按出库单拆分；同一单据内超过规则上限时继续拆分为后续拣货单。',
            self::Aggregate => '先按库位/商品/批次合并；超过规则上限时按路径顺序拆分为多个拣货单。',
        };
    }
}
