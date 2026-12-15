<?php

namespace App\Enums;

enum AgentAction: string
{
    case CreateTransfer = 'create_transfer';
    case AggregateInboundTasks = 'aggregate_inbound_tasks';
    case AssignInboundTask = 'assign_inbound_task';
    case CreateOutboundWave = 'create_outbound_wave';
    case ReleaseOutboundWave = 'release_outbound_wave';
    case ReviewOutboundTask = 'review_outbound_task';
    case ShipOutboundTask = 'ship_outbound_task';
    case ApproveDocument = 'approve_document';

    public function label(): string
    {
        return match ($this) {
            self::CreateTransfer => '创建调拨单',
            self::AggregateInboundTasks => '聚合入库任务',
            self::AssignInboundTask => '分配入库任务',
            self::CreateOutboundWave => '创建出库波次',
            self::ReleaseOutboundWave => '释放出库波次',
            self::ReviewOutboundTask => '复核出库任务',
            self::ShipOutboundTask => '确认出库发货',
            self::ApproveDocument => '审核单据',
        };
    }

    /**
     * 通过受控 AgentExecutionGrant 放行的服务权限；仍需管理员显式授予本动作。
     *
     * @return list<string>
     */
    public function grantablePermissions(): array
    {
        return match ($this) {
            self::AggregateInboundTasks => ['inbound.task.create', 'inbound.task.view'],
            self::AssignInboundTask => ['inbound.task.assign'],
            self::CreateOutboundWave => ['outbound.wave.create', 'outbound.wave.view'],
            self::ReleaseOutboundWave => ['outbound.wave.release'],
            self::ReviewOutboundTask => ['outbound.picking.review'],
            self::ShipOutboundTask => ['outbound.picking.ship'],
            self::CreateTransfer, self::ApproveDocument => [],
        };
    }
}
