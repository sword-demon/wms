<?php

namespace App\Support;

/**
 * 审计动作的中文名。
 *
 * 动作按"模块.资源.动作"命名（与权限码同一套习惯），这里只负责展示。
 */
final class AuditActions
{
    /**
     * @var array<string, string>
     */
    private const RESOURCES = [
        'auth' => '账号',
        'profile' => '个人资料',
        'warehouse' => '仓库',
        'zone' => '库区',
        'location' => '库位',
        'item' => '商品',
        'item_category' => '商品分类',
        'partner' => '往来单位',
        'document' => '单据',
        'inbound' => '入库单',
        'outbound' => '出库单',
        'move' => '移库单',
        'transfer' => '调拨单',
        'stocktake' => '盘点单',
        'opening' => '期初库存',
        'user' => '用户',
        'role' => '角色',
        'param' => '系统参数',
        'token' => '令牌',
        'task' => '作业任务',
        'rule' => '规则',
        'wave' => '出库波次',
        'plan' => '跨仓计划',
        'plan_policy' => '跨仓规划策略',
        'route' => '跨仓路线',
        'safety_stock' => '安全库存',
        'agent_authorization' => 'Agent 授权',
        'decision' => 'Agent 建议',
        'command' => 'Agent 执行命令',
        'manual_item' => 'Agent 人工处理项',
        'strategy' => '声明式策略',
    ];

    /**
     * @var array<string, string>
     */
    private const VERBS = [
        'login' => '登录',
        'login_failed' => '登录失败',
        'logout' => '退出登录',
        'logout_all' => '退出所有设备',
        'create' => '新增',
        'update' => '编辑',
        'disable' => '停用',
        'approve' => '审核',
        'void' => '作废',
        'import' => '导入',
        'count' => '录入实盘',
        'reset_password' => '重置密码',
        'password' => '修改密码',
        'revoke' => '撤销',
        'aggregate' => '聚合',
        'assign' => '分配',
        'progress' => '登记进度',
        'cancel' => '取消',
        'publish' => '发布',
        'generate' => '生成',
        'release' => '释放',
        'override' => '人工覆盖',
        'claim' => '领取',
        'pick' => '记录拣货',
        'short' => '登记短拣',
        'review' => '复核',
        'ship' => '发货',
        'resolve' => '处理',
        'resume_pick' => '恢复拣货',
        'confirm' => '确认',
        'adjust' => '调整',
        'grant' => '授予',
        'rollback' => '回滚',
        'complete' => '完成',
        'fail' => '失败',
    ];

    /**
     * 拼出来的中文名读不通时单独指定。
     *
     * @var array<string, string>
     */
    private const OVERRIDES = [
        'document.stocktake.count' => '录入实盘数量',
        'system.agent_authorization.grant' => '授予 Agent 授权',
        'system.agent_authorization.revoke' => '撤销 Agent 授权',
    ];

    /**
     * 支持两种写法：资源.动作（warehouse.create）与 模块.资源.动作（document.inbound.approve）。
     */
    public static function label(string $action): string
    {
        if (isset(self::OVERRIDES[$action])) {
            return self::OVERRIDES[$action];
        }

        $parts = explode('.', $action);
        $verb = array_pop($parts);
        $resource = array_pop($parts);

        if ($resource === null) {
            return $action;
        }

        $resourceLabel = self::RESOURCES[$resource] ?? null;
        $verbLabel = self::VERBS[$verb] ?? null;

        if ($resourceLabel === null || $verbLabel === null) {
            return $action;
        }

        // auth、profile 这类模块只有一个资源，直接用动作名。
        return $resource === 'auth' || $resource === 'profile' ? $verbLabel : $verbLabel.$resourceLabel;
    }
}
