<?php

namespace App\Support;

/**
 * 权限码清单。
 *
 * 清单只在这里维护一份，角色-权限关联表（role_permission）只存权限码字符串，
 * 避免清单在数据库里漂移。
 */
final class Permissions
{
    /**
     * 按模块分组的权限码与中文名。
     *
     * @return array<string, array{label: string, items: array<string, string>}>
     */
    public static function groups(): array
    {
        return [
            'basic' => [
                'label' => '基础数据',
                'items' => [
                    'basic.warehouse.view' => '查看仓库',
                    'basic.warehouse.create' => '新增仓库',
                    'basic.warehouse.update' => '编辑仓库',
                    'basic.warehouse.disable' => '停用仓库',
                    'basic.location.view' => '查看库区与库位',
                    'basic.location.create' => '新增库区与库位',
                    'basic.location.update' => '编辑库区与库位',
                    'basic.location.disable' => '停用库区与库位',
                    'basic.item.view' => '查看商品',
                    'basic.item.create' => '新增商品',
                    'basic.item.update' => '编辑商品',
                    'basic.item.disable' => '停用商品',
                    'basic.item.import' => '导入商品',
                    'basic.category.view' => '查看商品分类',
                    'basic.category.create' => '新增商品分类',
                    'basic.category.update' => '编辑商品分类',
                    'basic.category.disable' => '停用商品分类',
                    'basic.partner.view' => '查看往来单位',
                    'basic.partner.create' => '新增往来单位',
                    'basic.partner.update' => '编辑往来单位',
                    'basic.partner.disable' => '停用往来单位',
                ],
            ],
            'inbound' => [
                'label' => '入库管理',
                'items' => [
                    'inbound.order.view' => '查看入库单',
                    'inbound.order.create' => '新建入库单',
                    'inbound.order.update' => '编辑入库单',
                    'inbound.order.approve' => '审核入库单',
                    'inbound.order.void' => '作废入库单',
                    'inbound.task.view' => '查看入库作业任务',
                    'inbound.task.create' => '创建入库作业任务',
                    'inbound.task.assign' => '分配入库作业任务',
                    'inbound.task.execute' => '执行入库作业任务',
                    'inbound.task.cancel' => '取消入库作业任务',
                    'inbound.task.rule.manage' => '管理入库任务聚合规则',
                ],
            ],
            'outbound' => [
                'label' => '出库管理',
                'items' => [
                    'outbound.order.view' => '查看出库单',
                    'outbound.order.create' => '新建出库单',
                    'outbound.order.update' => '编辑出库单',
                    'outbound.order.approve' => '审核出库单',
                    'outbound.order.void' => '作废出库单',
                    'outbound.task.view' => '查看出库作业任务',
                    'outbound.task.create' => '创建出库作业任务',
                    'outbound.wave.view' => '查看出库波次',
                    'outbound.wave.create' => '创建出库波次',
                    'outbound.wave.release' => '释放出库波次',
                    'outbound.wave.cancel' => '取消出库波次',
                    'outbound.wave.override' => '人工覆盖拣货顺序',
                    'outbound.wave.rule.manage' => '管理出库波次规则',
                    'outbound.picking.claim' => '领取出库任务',
                    'outbound.picking.execute' => '记录出库拣货',
                    'outbound.picking.review' => '复核出库拣货',
                    'outbound.picking.ship' => '出库发货确认',
                    'outbound.picking.cancel' => '取消出库任务',
                    'outbound.picking.manage' => '处理出库任务异常',
                ],
            ],
            'stock' => [
                'label' => '库存管理',
                'items' => [
                    'stock.balance.view' => '查看库存余额',
                    'stock.ledger.view' => '查看库存流水',
                    'stock.move.view' => '查看移库单',
                    'stock.move.create' => '新建移库单',
                    'stock.move.update' => '编辑移库单',
                    'stock.move.approve' => '审核移库单',
                    'stock.move.void' => '作废移库单',
                    'stock.transfer.view' => '查看调拨单',
                    'stock.transfer.create' => '新建调拨单',
                    'stock.transfer.approve' => '审核调拨单',
                    'stock.transfer.void' => '作废调拨单',
                    'stock.transfer.plan.view' => '查看跨仓调度计划',
                    'stock.transfer.plan.create' => '生成跨仓调度计划',
                    'stock.transfer.plan.confirm' => '确认跨仓调度计划',
                    'stock.transfer.plan.adjust' => '人工调整跨仓调度计划',
                    'stock.transfer.plan.manage' => '管理跨仓规划配置',
                    'stock.opening.import' => '导入期初库存',
                ],
            ],
            'stocktake' => [
                'label' => '盘点管理',
                'items' => [
                    'stocktake.order.view' => '查看盘点单',
                    'stocktake.order.create' => '新建盘点单',
                    'stocktake.order.update' => '录入实盘数量',
                    'stocktake.order.approve' => '审核盘点单',
                    'stocktake.order.void' => '作废盘点单',
                ],
            ],
            'agent' => [
                'label' => 'Agent 建议与执行',
                'items' => [
                    'agent.decision.view' => '查看 Agent 建议与审计',
                    'agent.decision.run' => '触发 Agent 建议',
                    'agent.decision.override' => '记录 Agent 建议人工覆盖',
                    'agent.execution.run' => '触发 Agent 授权执行',
                    'agent.command.view' => '查看 Agent 执行命令',
                    'agent.manual.view' => '查看 Agent 人工处理列表',
                    'agent.manual.resolve' => '处理 Agent 人工处理项',
                ],
            ],
            'report' => [
                'label' => '报表',
                'items' => [
                    'report.balance.view' => '查看库存余额报表',
                    'report.inbound.view' => '查看入库报表',
                    'report.outbound.view' => '查看出库报表',
                    'report.stocktake.view' => '查看盘点报表',
                ],
            ],
            'system' => [
                'label' => '系统管理',
                'items' => [
                    'system.user.view' => '查看用户',
                    'system.user.create' => '新增用户',
                    'system.user.update' => '编辑用户',
                    'system.user.disable' => '停用用户',
                    'system.user.reset-password' => '重置用户密码',
                    'system.role.view' => '查看角色',
                    'system.role.create' => '新增角色',
                    'system.role.update' => '编辑角色',
                    'system.audit.view' => '查看审计日志',
                    'system.param.manage' => '管理系统参数',
                    'system.strategy.view' => '查看与模拟声明式策略',
                    'system.strategy.manage' => '管理声明式策略',
                    'system.agent.authorization.view' => '查看 Agent 执行授权',
                    'system.agent.authorization.manage' => '管理 Agent 执行授权',
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $codes = [];

        foreach (self::groups() as $group) {
            foreach ($group['items'] as $code => $label) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public static function isValid(string $code): bool
    {
        return in_array($code, self::all(), true);
    }

    public static function label(string $code): string
    {
        foreach (self::groups() as $group) {
            if (isset($group['items'][$code])) {
                return $group['items'][$code];
            }
        }

        return $code;
    }
}
