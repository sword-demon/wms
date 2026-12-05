import { createBrowserRouter, Navigate } from 'react-router';
import { DashboardLayout } from '../layouts/DashboardLayout';
import { DashboardPage } from '../pages/DashboardPage';
import { LoginPage } from '../pages/LoginPage';
import { NotFoundPage } from '../pages/NotFoundPage';
import { ProfilePage } from '../pages/ProfilePage';

import { ItemCategoryPage } from '../pages/basic/ItemCategoryPage';
import { ItemPage } from '../pages/basic/ItemPage';
import { LocationPage } from '../pages/basic/LocationPage';
import { PartnerPage } from '../pages/basic/PartnerPage';
import { WarehousePage } from '../pages/basic/WarehousePage';
import { ZonePage } from '../pages/basic/ZonePage';

import { InboundDetailPage } from '../pages/inbound/InboundDetailPage';
import { InboundFormPage } from '../pages/inbound/InboundFormPage';
import { InboundListPage } from '../pages/inbound/InboundListPage';

import { OutboundDetailPage } from '../pages/outbound/OutboundDetailPage';
import { OutboundFormPage } from '../pages/outbound/OutboundFormPage';
import { OutboundListPage } from '../pages/outbound/OutboundListPage';

import { InTransitPage } from '../pages/stock/InTransitPage';
import { MoveDetailPage } from '../pages/stock/MoveDetailPage';
import { MoveFormPage } from '../pages/stock/MoveFormPage';
import { MoveListPage } from '../pages/stock/MoveListPage';
import { OpeningImportPage } from '../pages/stock/OpeningImportPage';
import { ReportBalancePage } from '../pages/stock/ReportBalancePage';
import { ReportInboundPage } from '../pages/stock/ReportInboundPage';
import { ReportOutboundPage } from '../pages/stock/ReportOutboundPage';
import { ReportStocktakePage } from '../pages/stock/ReportStocktakePage';
import { StockBalancePage } from '../pages/stock/StockBalancePage';
import { StockLedgerPage } from '../pages/stock/StockLedgerPage';
import { TransferDetailPage } from '../pages/stock/TransferDetailPage';
import { TransferFormPage } from '../pages/stock/TransferFormPage';
import { TransferListPage } from '../pages/stock/TransferListPage';

import { StocktakeDetailPage } from '../pages/stocktake/StocktakeDetailPage';
import { StocktakeFormPage } from '../pages/stocktake/StocktakeFormPage';
import { StocktakePage } from '../pages/stocktake/StocktakePage';

import { AuditLogPage } from '../pages/system/AuditLogPage';
import { ParamPage } from '../pages/system/ParamPage';
import { RolePage } from '../pages/system/RolePage';
import { UserPage } from '../pages/system/UserPage';

import { GuestRoute, ProtectedRoute } from './guards';
import type { RouteHandle } from './types';

export const router = createBrowserRouter([
    {
        path: '/login',
        element: (
            <GuestRoute>
                <LoginPage />
            </GuestRoute>
        ),
        handle: { title: '登录' } satisfies RouteHandle,
    },
    {
        path: '/',
        element: (
            <ProtectedRoute>
                <DashboardLayout />
            </ProtectedRoute>
        ),
        children: [
            { index: true, element: <Navigate to="/dashboard" replace /> },
            {
                path: 'dashboard',
                element: <DashboardPage />,
                handle: { title: '仪表盘' } satisfies RouteHandle,
            },
            {
                path: 'profile',
                element: <ProfilePage />,
                handle: { title: '个人中心' } satisfies RouteHandle,
            },

            // 基础数据
            {
                path: 'basic/warehouses',
                element: <WarehousePage />,
                handle: { title: '仓库管理' } satisfies RouteHandle,
            },
            {
                path: 'basic/zones',
                element: <ZonePage />,
                handle: { title: '库区管理' } satisfies RouteHandle,
            },
            {
                path: 'basic/locations',
                element: <LocationPage />,
                handle: { title: '库位管理' } satisfies RouteHandle,
            },
            {
                path: 'basic/items',
                element: <ItemPage />,
                handle: { title: '商品管理' } satisfies RouteHandle,
            },
            {
                path: 'basic/item-categories',
                element: <ItemCategoryPage />,
                handle: { title: '商品分类管理' } satisfies RouteHandle,
            },
            {
                path: 'basic/partners',
                element: <PartnerPage />,
                handle: { title: '往来单位管理' } satisfies RouteHandle,
            },

            // 入库管理
            {
                path: 'inbound/orders',
                element: <InboundListPage />,
                handle: { title: '入库单' } satisfies RouteHandle,
            },
            {
                path: 'inbound/orders/new',
                element: <InboundFormPage />,
                handle: { title: '新建入库单' } satisfies RouteHandle,
            },
            {
                path: 'inbound/orders/:id/edit',
                element: <InboundFormPage />,
                handle: { title: '编辑入库单' } satisfies RouteHandle,
            },
            {
                path: 'inbound/orders/:id',
                element: <InboundDetailPage />,
                handle: { title: '入库单详情' } satisfies RouteHandle,
            },

            // 出库管理
            {
                path: 'outbound/orders',
                element: <OutboundListPage />,
                handle: { title: '出库单' } satisfies RouteHandle,
            },
            {
                path: 'outbound/orders/new',
                element: <OutboundFormPage />,
                handle: { title: '新建出库单' } satisfies RouteHandle,
            },
            {
                path: 'outbound/orders/:id/edit',
                element: <OutboundFormPage />,
                handle: { title: '编辑出库单' } satisfies RouteHandle,
            },
            {
                path: 'outbound/orders/:id',
                element: <OutboundDetailPage />,
                handle: { title: '出库单详情' } satisfies RouteHandle,
            },

            // 库存管理
            {
                path: 'stock/balances',
                element: <StockBalancePage />,
                handle: { title: '库存余额' } satisfies RouteHandle,
            },
            {
                path: 'stock/ledger',
                element: <StockLedgerPage />,
                handle: { title: '库存流水' } satisfies RouteHandle,
            },
            {
                path: 'stock/moves',
                element: <MoveListPage />,
                handle: { title: '移库单' } satisfies RouteHandle,
            },
            {
                path: 'stock/moves/new',
                element: <MoveFormPage />,
                handle: { title: '新建移库单' } satisfies RouteHandle,
            },
            {
                path: 'stock/moves/:id/edit',
                element: <MoveFormPage />,
                handle: { title: '编辑移库单' } satisfies RouteHandle,
            },
            {
                path: 'stock/moves/:id',
                element: <MoveDetailPage />,
                handle: { title: '移库单详情' } satisfies RouteHandle,
            },
            {
                path: 'stock/transfers',
                element: <TransferListPage />,
                handle: { title: '调拨单' } satisfies RouteHandle,
            },
            {
                path: 'stock/transfers/new',
                element: <TransferFormPage />,
                handle: { title: '新建调拨单' } satisfies RouteHandle,
            },
            {
                path: 'stock/transfers/:id',
                element: <TransferDetailPage />,
                handle: { title: '调拨单详情' } satisfies RouteHandle,
            },
            {
                path: 'stock/in-transit',
                element: <InTransitPage />,
                handle: { title: '在途库存' } satisfies RouteHandle,
            },
            {
                path: 'stock/opening-import',
                element: <OpeningImportPage />,
                handle: { title: '期初库存导入' } satisfies RouteHandle,
            },
            {
                path: 'stock/reports/balance',
                element: <ReportBalancePage />,
                handle: { title: '库存余额报表' } satisfies RouteHandle,
            },
            {
                path: 'stock/reports/inbound',
                element: <ReportInboundPage />,
                handle: { title: '入库报表' } satisfies RouteHandle,
            },
            {
                path: 'stock/reports/outbound',
                element: <ReportOutboundPage />,
                handle: { title: '出库报表' } satisfies RouteHandle,
            },
            {
                path: 'stock/reports/stocktake',
                element: <ReportStocktakePage />,
                handle: { title: '盘点报表' } satisfies RouteHandle,
            },

            // 盘点管理（第二阶段）
            {
                path: 'stocktake',
                element: <StocktakePage />,
                handle: { title: '盘点单' } satisfies RouteHandle,
            },
            {
                path: 'stocktake/new',
                element: <StocktakeFormPage />,
                handle: { title: '新建盘点单' } satisfies RouteHandle,
            },
            {
                path: 'stocktake/:id',
                element: <StocktakeDetailPage />,
                handle: { title: '盘点单详情' } satisfies RouteHandle,
            },

            // 系统管理
            {
                path: 'system/users',
                element: <UserPage />,
                handle: { title: '用户管理' } satisfies RouteHandle,
            },
            {
                path: 'system/roles',
                element: <RolePage />,
                handle: { title: '角色管理' } satisfies RouteHandle,
            },
            {
                path: 'system/audit-logs',
                element: <AuditLogPage />,
                handle: { title: '审计日志' } satisfies RouteHandle,
            },
            {
                path: 'system/params',
                element: <ParamPage />,
                handle: { title: '系统参数' } satisfies RouteHandle,
            },
        ],
    },
    { path: '*', element: <NotFoundPage /> },
]);
