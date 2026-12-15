<?php

use App\Http\Controllers\Api\V1\AgentAuthorizationController;
use App\Http\Controllers\Api\V1\AgentCommandController;
use App\Http\Controllers\Api\V1\AgentDecisionController;
use App\Http\Controllers\Api\V1\AgentManualItemController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\InboundTaskController;
use App\Http\Controllers\Api\V1\InboundTaskRuleController;
use App\Http\Controllers\Api\V1\InTransitController;
use App\Http\Controllers\Api\V1\ItemCategoryController;
use App\Http\Controllers\Api\V1\ItemController;
use App\Http\Controllers\Api\V1\LocationController;
use App\Http\Controllers\Api\V1\LocationRecommendationController;
use App\Http\Controllers\Api\V1\OpeningImportController;
use App\Http\Controllers\Api\V1\OutboundSuggestionController;
use App\Http\Controllers\Api\V1\OutboundTaskController;
use App\Http\Controllers\Api\V1\OutboundWaveController;
use App\Http\Controllers\Api\V1\OutboundWaveRuleController;
use App\Http\Controllers\Api\V1\ParamController;
use App\Http\Controllers\Api\V1\PartnerController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\StockBalanceController;
use App\Http\Controllers\Api\V1\StockLedgerController;
use App\Http\Controllers\Api\V1\StockReservationController;
use App\Http\Controllers\Api\V1\StocktakeController;
use App\Http\Controllers\Api\V1\StrategyController;
use App\Http\Controllers\Api\V1\TokenController;
use App\Http\Controllers\Api\V1\TransferController;
use App\Http\Controllers\Api\V1\TransferPlanController;
use App\Http\Controllers\Api\V1\TransferPlanningConfigController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\WarehouseController;
use App\Http\Controllers\Api\V1\ZoneController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API 路由
|--------------------------------------------------------------------------
|
| 前端 SPA（frontend/）通过 Bearer 令牌调用这些接口。
| 统一前缀：/api/v1
|
*/

Route::prefix('v1')->group(function (): void {
    Route::prefix('auth')->group(function (): void {
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
            Route::post('logout-all', [AuthController::class, 'logoutAll']);
            Route::get('tokens', [TokenController::class, 'index']);
            Route::delete('tokens/{token}', [TokenController::class, 'destroy'])
                ->whereNumber('token');
        });
    });

    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        Route::get('dashboard/summary', [DashboardController::class, 'summary']);

        Route::put('profile', [ProfileController::class, 'update']);
        Route::put('profile/password', [ProfileController::class, 'updatePassword']);

        // 基础数据：仓库
        Route::get('warehouses', [WarehouseController::class, 'index'])->middleware('permission:basic.warehouse.view');
        Route::post('warehouses', [WarehouseController::class, 'store'])->middleware('permission:basic.warehouse.create');
        Route::put('warehouses/{warehouse}', [WarehouseController::class, 'update'])->middleware('permission:basic.warehouse.update');
        Route::post('warehouses/{warehouse}/disable', [WarehouseController::class, 'disable'])->middleware('permission:basic.warehouse.disable');

        // 基础数据：库区与库位
        Route::get('zones', [ZoneController::class, 'index'])->middleware('permission:basic.location.view');
        Route::post('zones', [ZoneController::class, 'store'])->middleware('permission:basic.location.create');
        Route::put('zones/{zone}', [ZoneController::class, 'update'])->middleware('permission:basic.location.update');
        Route::post('zones/{zone}/disable', [ZoneController::class, 'disable'])->middleware('permission:basic.location.disable');

        Route::get('locations', [LocationController::class, 'index'])->middleware('permission:basic.location.view');
        Route::get('locations/recommendations', [LocationRecommendationController::class, 'index'])->middleware('permission:basic.location.view');
        Route::post('locations', [LocationController::class, 'store'])->middleware('permission:basic.location.create');
        Route::post('locations/import', [LocationController::class, 'import'])->middleware('permission:basic.location.create');
        Route::put('locations/{location}', [LocationController::class, 'update'])->middleware('permission:basic.location.update');
        Route::post('locations/{location}/disable', [LocationController::class, 'disable'])->middleware('permission:basic.location.disable');

        // 基础数据：商品与分类
        Route::get('item-categories', [ItemCategoryController::class, 'index'])->middleware('permission:basic.category.view');
        Route::post('item-categories', [ItemCategoryController::class, 'store'])->middleware('permission:basic.category.create');
        Route::put('item-categories/{itemCategory}', [ItemCategoryController::class, 'update'])->middleware('permission:basic.category.update');
        Route::post('item-categories/{itemCategory}/disable', [ItemCategoryController::class, 'disable'])->middleware('permission:basic.category.disable');

        Route::get('items', [ItemController::class, 'index'])->middleware('permission:basic.item.view');
        Route::post('items', [ItemController::class, 'store'])->middleware('permission:basic.item.create');
        Route::post('items/import', [ItemController::class, 'import'])->middleware('permission:basic.item.import');
        Route::put('items/{item}', [ItemController::class, 'update'])->middleware('permission:basic.item.update');
        Route::post('items/{item}/disable', [ItemController::class, 'disable'])->middleware('permission:basic.item.disable');

        // 基础数据：往来单位
        Route::get('partners', [PartnerController::class, 'index'])->middleware('permission:basic.partner.view');
        Route::post('partners', [PartnerController::class, 'store'])->middleware('permission:basic.partner.create');
        Route::put('partners/{partner}', [PartnerController::class, 'update'])->middleware('permission:basic.partner.update');
        Route::post('partners/{partner}/disable', [PartnerController::class, 'disable'])->middleware('permission:basic.partner.disable');

        // 库存
        Route::get('stock/balances', [StockBalanceController::class, 'index'])->middleware('permission:stock.balance.view');
        Route::get('stock/ledger', [StockLedgerController::class, 'index'])->middleware('permission:stock.ledger.view');
        Route::get('stock/outbound-suggestions', [OutboundSuggestionController::class, 'index'])->middleware('permission:outbound.order.view');
        Route::get('stock/reservations', [StockReservationController::class, 'index'])->middleware('permission:stock.balance.view');
        Route::post('stock/reservations', [StockReservationController::class, 'store'])
            ->middleware('permission:outbound.order.update');
        Route::get('stock/in-transit', [InTransitController::class, 'index'])->middleware('permission:stock.transfer.view');
        Route::post('stock/opening-import', [OpeningImportController::class, 'store'])->middleware('permission:stock.opening.import');

        // 单据（入库 / 出库 / 移库 / 调拨 / 盘点共用，权限按单据类型在控制器内判定）
        Route::get('documents', [DocumentController::class, 'index']);
        Route::post('documents', [DocumentController::class, 'store']);
        Route::get('documents/{document}', [DocumentController::class, 'show']);
        Route::put('documents/{document}', [DocumentController::class, 'update']);
        Route::post('documents/{document}/approve', [DocumentController::class, 'approve']);
        Route::post('documents/{document}/void', [DocumentController::class, 'void']);

        Route::post('transfers', [TransferController::class, 'store']);
        Route::post('transfers/{document}/approve', [TransferController::class, 'approve']);
        Route::post('transfers/{document}/void', [TransferController::class, 'void']);

        // 跨仓调度：配置、建议、人工调整与确认生成调拨单
        Route::get('transfer-planning/config', [TransferPlanningConfigController::class, 'index'])
            ->middleware('permission:stock.transfer.plan.view');
        Route::put('safety-stocks', [TransferPlanningConfigController::class, 'upsertSafetyStock'])
            ->middleware('permission:stock.transfer.plan.manage');
        Route::put('transfer-routes', [TransferPlanningConfigController::class, 'upsertRoute'])
            ->middleware('permission:stock.transfer.plan.manage');
        Route::post('transfer-plan-policies', [TransferPlanningConfigController::class, 'publishPolicy'])
            ->middleware('permission:stock.transfer.plan.manage');
        Route::post('transfer-plans/preview', [TransferPlanController::class, 'preview'])
            ->middleware('permission:stock.transfer.plan.view');
        Route::get('transfer-plans', [TransferPlanController::class, 'index'])
            ->middleware('permission:stock.transfer.plan.view');
        Route::post('transfer-plans', [TransferPlanController::class, 'store'])
            ->middleware('permission:stock.transfer.plan.create');
        Route::get('transfer-plans/{plan}', [TransferPlanController::class, 'show'])
            ->middleware('permission:stock.transfer.plan.view')
            ->whereNumber('plan');
        Route::post('transfer-plans/{plan}/adjust', [TransferPlanController::class, 'adjust'])
            ->middleware('permission:stock.transfer.plan.adjust')
            ->whereNumber('plan');
        Route::post('transfer-plans/{plan}/confirm', [TransferPlanController::class, 'confirm'])
            ->middleware('permission:stock.transfer.plan.confirm')
            ->whereNumber('plan');

        // 入库作业任务：聚合/拆分、分配、进度与取消
        Route::get('inbound-task-rules', [InboundTaskRuleController::class, 'index'])->middleware('permission:inbound.task.view');
        Route::post('inbound-task-rules', [InboundTaskRuleController::class, 'store'])->middleware('permission:inbound.task.rule.manage');
        Route::get('inbound-tasks/suggestions', [InboundTaskController::class, 'suggestions'])->middleware('permission:inbound.task.view');
        Route::get('inbound-tasks/manual-queue', [InboundTaskController::class, 'manualQueue'])->middleware('permission:inbound.task.view');
        Route::post('inbound-tasks/aggregate', [InboundTaskController::class, 'aggregate'])->middleware('permission:inbound.task.create');
        Route::get('inbound-tasks', [InboundTaskController::class, 'index'])->middleware('permission:inbound.task.view');
        Route::post('inbound-tasks', [InboundTaskController::class, 'store'])->middleware('permission:inbound.task.create');
        Route::get('inbound-tasks/{task}', [InboundTaskController::class, 'show'])
            ->middleware('permission:inbound.task.view')
            ->whereNumber('task');
        Route::post('inbound-tasks/{task}/assign', [InboundTaskController::class, 'assign'])
            ->middleware('permission:inbound.task.assign')
            ->whereNumber('task');
        Route::post('inbound-tasks/{task}/progress', [InboundTaskController::class, 'progress'])
            ->middleware('permission:inbound.task.execute')
            ->whereNumber('task');
        Route::post('inbound-tasks/{task}/cancel', [InboundTaskController::class, 'cancel'])
            ->middleware('permission:inbound.task.cancel')
            ->whereNumber('task');

        // 出库波次与拣货：任务、规则版本、预览、波次、人工覆盖
        Route::get('outbound-wave-rules', [OutboundWaveRuleController::class, 'index'])->middleware('permission:outbound.wave.view');
        Route::post('outbound-wave-rules', [OutboundWaveRuleController::class, 'store'])->middleware('permission:outbound.wave.rule.manage');
        Route::get('outbound-tasks', [OutboundTaskController::class, 'index'])->middleware('permission:outbound.task.view');
        Route::get('outbound-tasks/manual-queue', [OutboundTaskController::class, 'manualQueue'])->middleware('permission:outbound.picking.manage');
        Route::post('outbound-tasks/manual-queue/{item}/resolve', [OutboundTaskController::class, 'manualResolve'])
            ->middleware('permission:outbound.picking.manage')
            ->whereNumber('item');
        Route::post('outbound-tasks/generate', [OutboundTaskController::class, 'generate'])->middleware('permission:outbound.task.create');
        Route::post('outbound-tasks', [OutboundTaskController::class, 'store'])->middleware('permission:outbound.task.create');
        Route::get('outbound-tasks/{task}', [OutboundTaskController::class, 'show'])
            ->middleware('permission:outbound.task.view')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/claim', [OutboundTaskController::class, 'claim'])
            ->middleware('permission:outbound.picking.claim')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/picks', [OutboundTaskController::class, 'recordPick'])
            ->middleware('permission:outbound.picking.execute')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/short-picks', [OutboundTaskController::class, 'reportShort'])
            ->middleware('permission:outbound.picking.execute')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/resume-pick', [OutboundTaskController::class, 'resumePick'])
            ->middleware('permission:outbound.picking.execute')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/review', [OutboundTaskController::class, 'review'])
            ->middleware('permission:outbound.picking.review')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/ship', [OutboundTaskController::class, 'ship'])
            ->middleware('permission:outbound.picking.ship')
            ->whereNumber('task');
        Route::post('outbound-tasks/{task}/cancel', [OutboundTaskController::class, 'cancel'])
            ->middleware('permission:outbound.picking.cancel')
            ->whereNumber('task');
        Route::get('outbound-waves', [OutboundWaveController::class, 'index'])->middleware('permission:outbound.wave.view');
        Route::get('outbound-waves/preview', [OutboundWaveController::class, 'preview'])->middleware('permission:outbound.wave.view');
        Route::post('outbound-waves', [OutboundWaveController::class, 'store'])->middleware('permission:outbound.wave.create');
        Route::get('outbound-waves/{wave}', [OutboundWaveController::class, 'show'])
            ->middleware('permission:outbound.wave.view')
            ->whereNumber('wave');
        Route::post('outbound-waves/{wave}/release', [OutboundWaveController::class, 'release'])
            ->middleware('permission:outbound.wave.release')
            ->whereNumber('wave');
        Route::post('outbound-waves/{wave}/cancel', [OutboundWaveController::class, 'cancel'])
            ->middleware('permission:outbound.wave.cancel')
            ->whereNumber('wave');
        Route::get('outbound-waves/{wave}/picking-plan', [OutboundWaveController::class, 'pickingPlan'])
            ->middleware('permission:outbound.wave.view')
            ->whereNumber('wave');
        Route::post('outbound-waves/{wave}/overrides', [OutboundWaveController::class, 'override'])
            ->middleware('permission:outbound.wave.override')
            ->whereNumber('wave');

        // 盘点：范围在创建时确定，之后只能录入实盘数量与审核
        Route::post('stocktakes', [StocktakeController::class, 'store'])->middleware('permission:stocktake.order.create');
        Route::put('stocktakes/{document}/counts', [StocktakeController::class, 'counts'])->middleware('permission:stocktake.order.update');
        Route::post('stocktakes/{document}/approve', [StocktakeController::class, 'approve'])->middleware('permission:stocktake.order.approve');

        // 报表
        Route::get('reports/balance', [ReportController::class, 'balance'])->middleware('permission:report.balance.view');
        Route::get('reports/inbound', [ReportController::class, 'inbound'])->middleware('permission:report.inbound.view');
        Route::get('reports/outbound', [ReportController::class, 'outbound'])->middleware('permission:report.outbound.view');
        Route::get('reports/stocktake', [ReportController::class, 'stocktake'])->middleware('permission:report.stocktake.view');

        // 系统管理
        Route::get('users', [UserController::class, 'index'])->middleware('permission:system.user.view');
        Route::post('users', [UserController::class, 'store'])->middleware('permission:system.user.create');
        Route::put('users/{user}', [UserController::class, 'update'])->middleware('permission:system.user.update');
        Route::post('users/{user}/disable', [UserController::class, 'disable'])->middleware('permission:system.user.disable');
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware('permission:system.user.reset-password');

        Route::get('roles', [RoleController::class, 'index'])->middleware('permission:system.role.view');
        Route::post('roles', [RoleController::class, 'store'])->middleware('permission:system.role.create');
        Route::put('roles/{role}', [RoleController::class, 'update'])->middleware('permission:system.role.update');
        Route::get('permissions', [RoleController::class, 'permissions'])->middleware('permission:system.role.view');

        Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('permission:system.audit.view');
        Route::get('agent-authorizations', [AgentAuthorizationController::class, 'index'])
            ->middleware('permission:system.agent.authorization.view');
        Route::post('agent-authorizations', [AgentAuthorizationController::class, 'store'])
            ->middleware('permission:system.agent.authorization.manage');
        Route::post('agent-authorizations/{authorization}/revoke', [AgentAuthorizationController::class, 'revoke'])
            ->middleware('permission:system.agent.authorization.manage')
            ->whereNumber('authorization');

        // Agent 结构化建议与决策审计（默认只读/建议）
        Route::post('agent-decisions', [AgentDecisionController::class, 'store'])
            ->middleware(['permission:agent.decision.run', 'throttle:agent-decisions']);
        Route::get('agent-decisions', [AgentDecisionController::class, 'index'])
            ->middleware('permission:agent.decision.view');
        Route::get('agent-decisions/{decision}', [AgentDecisionController::class, 'show'])
            ->middleware('permission:agent.decision.view')
            ->whereNumber('decision');
        Route::post('agent-decisions/{decision}/override', [AgentDecisionController::class, 'override'])
            ->middleware('permission:agent.decision.override')
            ->whereNumber('decision');

        // Agent 授权执行与人工接管
        Route::post('agent-commands', [AgentCommandController::class, 'store'])
            ->middleware(['permission:agent.execution.run', 'throttle:agent-commands']);
        Route::get('agent-commands', [AgentCommandController::class, 'index'])
            ->middleware('permission:agent.command.view');
        Route::get('agent-commands/{command}', [AgentCommandController::class, 'show'])
            ->middleware('permission:agent.command.view')
            ->whereNumber('command');
        Route::get('agent-manual-items', [AgentManualItemController::class, 'index'])
            ->middleware('permission:agent.manual.view');
        Route::get('agent-manual-items/{manualItem}', [AgentManualItemController::class, 'show'])
            ->middleware('permission:agent.manual.view')
            ->whereNumber('manualItem');
        Route::post('agent-manual-items/{manualItem}/resolve', [AgentManualItemController::class, 'resolve'])
            ->middleware('permission:agent.manual.resolve')
            ->whereNumber('manualItem');

        // 受限声明式策略：查看/模拟与草稿、发布、停用、回滚
        Route::get('strategies', [StrategyController::class, 'index'])
            ->middleware('permission:system.strategy.view');
        Route::get('strategies/{type}', [StrategyController::class, 'show'])
            ->middleware('permission:system.strategy.view');
        Route::post('strategies/{type}/drafts', [StrategyController::class, 'createDraft'])
            ->middleware('permission:system.strategy.manage');
        Route::post('strategies/{type}/simulate', [StrategyController::class, 'simulate'])
            ->middleware('permission:system.strategy.view');
        Route::put('strategies/versions/{version}/draft', [StrategyController::class, 'updateDraft'])
            ->middleware('permission:system.strategy.manage')
            ->whereNumber('version');
        Route::post('strategies/versions/{version}/publish', [StrategyController::class, 'publish'])
            ->middleware('permission:system.strategy.manage')
            ->whereNumber('version');
        Route::post('strategies/versions/{version}/disable', [StrategyController::class, 'disable'])
            ->middleware('permission:system.strategy.manage')
            ->whereNumber('version');
        Route::post('strategies/versions/{version}/rollback', [StrategyController::class, 'rollback'])
            ->middleware('permission:system.strategy.manage')
            ->whereNumber('version');

        // 参数值对所有登录用户可读（前端按参数调整分页与提示），只有管理员能改
        Route::get('params', [ParamController::class, 'index']);
        Route::put('params/{key}', [ParamController::class, 'update'])->middleware('permission:system.param.manage');
    });
});
