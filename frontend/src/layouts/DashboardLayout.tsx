import { useEffect, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import {
    App,
    Avatar,
    Breadcrumb,
    Button,
    Dropdown,
    Layout,
    Menu,
    Space,
    Typography,
} from 'antd';
import type { BreadcrumbProps, MenuProps } from 'antd';
import {
    DashboardOutlined,
    DatabaseOutlined,
    HomeOutlined,
    InboxOutlined,
    LogoutOutlined,
    MenuFoldOutlined,
    MenuUnfoldOutlined,
    PoweroffOutlined,
    ProfileOutlined,
    SwapOutlined,
    ToolOutlined,
    UserOutlined,
} from '@ant-design/icons';
import { Outlet, useLocation, useMatches, useNavigate } from 'react-router';
import { useAuth } from '../context/AuthContext';
import type { RouteHandle } from '../router/types';
import { PERMISSION_PREFIX, permission } from '../lib/permissions';

const { Header, Sider, Content, Footer } = Layout;

const APP_NAME = import.meta.env.VITE_APP_NAME || 'WMS 管理后台';

interface MenuEntry {
    key: string;
    label: string;
    icon?: ReactNode;
    /** 需要的权限码；父级菜单按子项自动判断是否显示。 */
    permission?: string;
    children?: MenuEntry[];
}

const menuGroups: MenuEntry[] = [
    {
        key: 'basic',
        label: '基础数据',
        icon: <DatabaseOutlined />,
        children: [
            {
                key: '/basic/warehouses',
                label: '仓库管理',
                permission: permission(PERMISSION_PREFIX.warehouse, 'view'),
            },
            {
                key: '/basic/zones',
                label: '库区管理',
                permission: permission(PERMISSION_PREFIX.location, 'view'),
            },
            {
                key: '/basic/locations',
                label: '库位管理',
                permission: permission(PERMISSION_PREFIX.location, 'view'),
            },
            {
                key: '/basic/items',
                label: '商品管理',
                permission: permission(PERMISSION_PREFIX.item, 'view'),
            },
            {
                key: '/basic/item-categories',
                label: '商品分类',
                permission: permission(PERMISSION_PREFIX.category, 'view'),
            },
            {
                key: '/basic/partners',
                label: '往来单位',
                permission: permission(PERMISSION_PREFIX.partner, 'view'),
            },
        ],
    },
    {
        key: 'inbound',
        label: '入库管理',
        icon: <InboxOutlined />,
        children: [
            {
                key: '/inbound/orders',
                label: '入库单',
                permission: permission(PERMISSION_PREFIX.inbound, 'view'),
            },
        ],
    },
    {
        key: 'outbound',
        label: '出库管理',
        icon: <ProfileOutlined />,
        children: [
            {
                key: '/outbound/orders',
                label: '出库单',
                permission: permission(PERMISSION_PREFIX.outbound, 'view'),
            },
        ],
    },
    {
        key: 'stock',
        label: '库存管理',
        icon: <ToolOutlined />,
        children: [
            {
                key: '/stock/balances',
                label: '库存余额',
                permission: permission(PERMISSION_PREFIX.balance, 'view'),
            },
            {
                key: '/stock/ledger',
                label: '库存流水',
                permission: permission(PERMISSION_PREFIX.ledger, 'view'),
            },
            {
                key: '/stock/moves',
                label: '移库单',
                permission: permission(PERMISSION_PREFIX.move, 'view'),
            },
            {
                key: '/stock/transfers',
                label: '调拨单',
                permission: permission(PERMISSION_PREFIX.transfer, 'view'),
            },
            {
                key: '/stock/in-transit',
                label: '在途库存',
                permission: permission(PERMISSION_PREFIX.transfer, 'view'),
            },
            {
                key: '/stock/opening-import',
                label: '期初导入',
                permission: permission(PERMISSION_PREFIX.opening, 'import'),
            },
            {
                key: 'stock-reports',
                label: '报表',
                icon: <DatabaseOutlined />,
                children: [
                    {
                        key: '/stock/reports/balance',
                        label: '库存余额报表',
                        permission: permission(PERMISSION_PREFIX.reportBalance, 'view'),
                    },
                    {
                        key: '/stock/reports/inbound',
                        label: '入库报表',
                        permission: permission(PERMISSION_PREFIX.reportInbound, 'view'),
                    },
                    {
                        key: '/stock/reports/outbound',
                        label: '出库报表',
                        permission: permission(PERMISSION_PREFIX.reportOutbound, 'view'),
                    },
                    {
                        key: '/stock/reports/stocktake',
                        label: '盘点报表',
                        permission: permission(PERMISSION_PREFIX.reportStocktake, 'view'),
                    },
                ],
            },
        ],
    },
    {
        key: 'stocktake',
        label: '盘点管理',
        icon: <SwapOutlined />,
        children: [
            {
                key: '/stocktake',
                label: '盘点单',
                permission: permission(PERMISSION_PREFIX.stocktake, 'view'),
            },
        ],
    },
    {
        key: 'system',
        label: '系统管理',
        icon: <UserOutlined />,
        children: [
            {
                key: '/system/users',
                label: '用户管理',
                permission: permission(PERMISSION_PREFIX.user, 'view'),
            },
            {
                key: '/system/roles',
                label: '角色管理',
                permission: permission(PERMISSION_PREFIX.role, 'view'),
            },
            {
                key: '/system/audit-logs',
                label: '审计日志',
                permission: permission(PERMISSION_PREFIX.audit, 'view'),
            },
            {
                key: '/system/params',
                label: '系统参数',
                permission: permission(PERMISSION_PREFIX.param, 'manage'),
            },
        ],
    },
];

export function DashboardLayout() {
    const { user, logout, logoutAll, hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const location = useLocation();
    const matches = useMatches();
    const [collapsed, setCollapsed] = useState(false);
    const [openKeys, setOpenKeys] = useState<string[]>([]);

    const visibleGroups = useMemo<MenuEntry[]>(() => {
        const result: MenuEntry[] = [];

        for (const group of menuGroups) {
            const children: MenuEntry[] = [];

            for (const child of group.children ?? []) {
                if (!child.children) {
                    if (!child.permission || hasPermission(child.permission)) {
                        children.push(child);
                    }

                    continue;
                }

                const visibleChildren = child.children.filter(
                    (item) => !item.permission || hasPermission(item.permission),
                );

                if (visibleChildren.length > 0) {
                    children.push({ ...child, children: visibleChildren });
                }
            }

            if (children.length > 0) {
                result.push({ ...group, children });
            }
        }

        return result;
    }, [hasPermission]);

    const menuItems: MenuProps['items'] = [
        { key: '/dashboard', icon: <DashboardOutlined />, label: '仪表盘' },
        ...visibleGroups.map((group) => ({
            key: group.key,
            icon: group.icon,
            label: group.label,
            children: (group.children ?? []).map((child) =>
                child.children
                    ? {
                          key: child.key,
                          icon: child.icon,
                          label: child.label,
                          children: child.children.map((item) => ({
                              key: item.key,
                              label: item.label,
                          })),
                      }
                    : {
                          key: child.key,
                          label: child.label,
                      },
            ),
        })),
    ];

    useEffect(() => {
        const group = visibleGroups.find((item) =>
            (item.children ?? []).some(
                (child) =>
                    child.key === location.pathname ||
                    (child.children ?? []).some((sub) => sub.key === location.pathname),
            ),
        );

        if (!group) {
            return;
        }

        setOpenKeys((previous) =>
            previous.includes(group.key) ? previous : [...previous, group.key],
        );
    }, [location.pathname, visibleGroups]);

    const breadcrumbItems: BreadcrumbProps['items'] = [
        {
            title: (
                <button
                    type="button"
                    className="cursor-pointer border-0 bg-transparent p-0"
                    onClick={() => navigate('/dashboard')}
                >
                    <HomeOutlined />
                </button>
            ),
        },
        ...matches
            .map((match) => match.handle as RouteHandle | undefined)
            .filter((handle): handle is RouteHandle => Boolean(handle?.title))
            .map((handle) => ({ title: handle.title })),
    ];

    const userMenuItems: MenuProps['items'] = [
        { key: 'profile', icon: <UserOutlined />, label: '个人中心' },
        { type: 'divider' },
        { key: 'logout', icon: <LogoutOutlined />, label: '退出登录' },
        {
            key: 'logout-all',
            icon: <PoweroffOutlined />,
            label: '退出所有设备',
            danger: true,
        },
    ];

    const handleUserMenuClick: MenuProps['onClick'] = async ({ key }) => {
        if (key === 'profile') {
            navigate('/profile');
            return;
        }

        const isAll = key === 'logout-all';

        try {
            await (isAll ? logoutAll() : logout());
            message.success(isAll ? '已退出所有设备' : '已退出登录');
        } catch {
            // 令牌可能已失效，本地登录态同样需要清理。
        } finally {
            navigate('/login', { replace: true });
        }
    };

    return (
        <Layout className="!min-h-screen">
            <Sider
                collapsible
                collapsed={collapsed}
                onCollapse={setCollapsed}
                trigger={null}
                width={220}
            >
                <div className="flex h-16 items-center justify-center gap-2 px-4">
                    <div className="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-blue-600 font-semibold text-white">
                        W
                    </div>
                    {!collapsed && (
                        <Typography.Text strong className="!text-white">
                            {APP_NAME}
                        </Typography.Text>
                    )}
                </div>
                <Menu
                    theme="dark"
                    mode="inline"
                    items={menuItems}
                    selectedKeys={[location.pathname]}
                    openKeys={openKeys}
                    onOpenChange={(keys) => setOpenKeys(keys as string[])}
                    onClick={({ key }) => {
                        if (key.startsWith('/')) {
                            navigate(key);
                        }
                    }}
                />
            </Sider>

            <Layout className="min-w-0">
                <Header className="flex items-center justify-between !bg-white !px-4 shadow-sm">
                    <Space size="middle">
                        <Button
                            type="text"
                            aria-label="切换侧边栏"
                            icon={collapsed ? <MenuUnfoldOutlined /> : <MenuFoldOutlined />}
                            onClick={() => setCollapsed((value) => !value)}
                        />
                        <Breadcrumb items={breadcrumbItems} />
                    </Space>

                    <Dropdown menu={{ items: userMenuItems, onClick: handleUserMenuClick }}>
                        <button
                            type="button"
                            className="flex cursor-pointer items-center gap-2 rounded-md border-0 bg-transparent px-2 py-1 hover:bg-gray-100"
                        >
                            <Avatar size="small" icon={<UserOutlined />} />
                            <span className="hidden sm:inline">{user?.name}</span>
                        </button>
                    </Dropdown>
                </Header>

                <Content className="p-4 sm:p-6">
                    <div className="mx-auto w-full max-w-7xl">
                        <Outlet />
                    </div>
                </Content>

                <Footer className="text-center text-gray-500">
                    © {new Date().getFullYear()} {APP_NAME}
                </Footer>
            </Layout>
        </Layout>
    );
}
