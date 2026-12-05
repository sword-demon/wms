import { useCallback, useEffect, useMemo, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Input, Popover, Result, Select, Table, Typography } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { auditLogApi } from '../../api/endpoints';
import type { AuditLogRow } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { FILTER_FORM_CLASS } from '../../lib/form';

interface FilterValues {
    action?: string;
    target_type?: string;
    q?: string;
    date_range?: [unknown, unknown];
}

/** 后端会写入的动作（app/Support/AuditActions.php 与各控制器的 audit 调用）。 */
const ACTION_OPTIONS = [
    'auth.login',
    'auth.login_failed',
    'auth.logout',
    'auth.logout_all',
    'auth.token.revoke',
    'profile.update',
    'profile.password',
    'warehouse.create',
    'warehouse.update',
    'warehouse.disable',
    'zone.create',
    'zone.update',
    'zone.disable',
    'location.create',
    'location.update',
    'location.disable',
    'location.import',
    'item.create',
    'item.update',
    'item.disable',
    'item.import',
    'item_category.create',
    'item_category.update',
    'item_category.disable',
    'partner.create',
    'partner.update',
    'partner.disable',
    'document.inbound.create',
    'document.inbound.update',
    'document.inbound.approve',
    'document.inbound.void',
    'document.outbound.create',
    'document.outbound.update',
    'document.outbound.approve',
    'document.outbound.void',
    'document.move.create',
    'document.move.update',
    'document.move.approve',
    'document.move.void',
    'document.transfer.create',
    'document.transfer.approve',
    'document.transfer.void',
    'document.stocktake.create',
    'document.stocktake.count',
    'document.stocktake.approve',
    'opening.import',
    'user.create',
    'user.update',
    'user.disable',
    'user.reset_password',
    'role.create',
    'role.update',
    'param.update',
].map((action) => ({ value: action, label: action }));

/** 审计目标类型（app/Services/AuditLogger.php 的 TARGET_TYPES）。 */
const TARGET_TYPE_OPTIONS = [
    'document',
    'warehouse',
    'zone',
    'location',
    'item',
    'item_category',
    'partner',
    'user',
    'role',
    'param',
].map((type) => ({ value: type, label: type }));

/**
 * 审计日志：记录各模块的关键操作，可按动作、目标类型与时间范围筛选。
 */
export function AuditLogPage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<FilterValues>();

    const [rows, setRows] = useState<AuditLogRow[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});

    const canView = hasPermission(permission(PERMISSION_PREFIX.audit, 'view'));

    const load = useCallback(() => {
        if (!canView) {
            return;
        }

        let cancelled = false;

        setLoading(true);

        auditLogApi
            .list({ ...filters, page, per_page: perPage })
            .then((result) => {
                if (cancelled) {
                    return;
                }

                setRows(result.data);
                setTotal(result.meta.total);
            })
            .catch((error: unknown) => {
                if (!cancelled) {
                    message.error(error instanceof ApiError ? error.message : '加载失败，请稍后重试');
                }
            })
            .finally(() => {
                if (!cancelled) {
                    setLoading(false);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [canView, filters, page, perPage, message]);

    useEffect(() => load(), [load]);

    const columns: TableProps<AuditLogRow>['columns'] = useMemo(
        () => [
            {
                title: '时间',
                dataIndex: 'created_at',
                key: 'created_at',
                width: 180,
                render: (value: string) => formatDateTime(value),
            },
            {
                title: '操作人',
                key: 'user',
                width: 180,
                render: (_, record) =>
                    record.user ? `${record.user.name}（${record.user.email}）` : '—',
            },
            {
                title: '动作',
                key: 'action',
                width: 220,
                render: (_, record) => (
                    <span>
                        {record.action_label}
                        <Typography.Text type="secondary" className="!ml-2">
                            {record.action}
                        </Typography.Text>
                    </span>
                ),
            },
            {
                title: '目标',
                key: 'target',
                width: 160,
                render: (_, record) =>
                    record.target_type ? `${record.target_type} #${record.target_id}` : '—',
            },
            {
                title: '内容',
                key: 'payload',
                width: 260,
                render: (_, record) =>
                    record.payload ? (
                        <Popover
                            title="操作内容"
                            content={
                                <pre className="max-w-[460px] overflow-auto whitespace-pre-wrap break-all text-xs">
                                    {JSON.stringify(record.payload, null, 2)}
                                </pre>
                            }
                        >
                            <Typography.Text code className="!cursor-pointer">
                                {JSON.stringify(record.payload)}
                            </Typography.Text>
                        </Popover>
                    ) : (
                        '—'
                    ),
            },
            {
                title: 'IP',
                dataIndex: 'ip',
                key: 'ip',
                width: 140,
                render: (value: string | null) => value ?? '—',
            },
        ],
        [],
    );

    if (!canView) {
        return (
            <Result
                status="403"
                title="403"
                subTitle="没有查看审计日志的权限。"
                extra={
                    <Button type="primary" onClick={() => window.history.back()}>
                        返回
                    </Button>
                }
            />
        );
    }

    return (
        <div className="flex flex-col gap-4">
            <Typography.Title level={4} className="!mb-0">
                审计日志
            </Typography.Title>

            <Card>
                <Form<FilterValues>
                    form={filterForm}
                    layout="inline"
                    className={FILTER_FORM_CLASS}
                    onFinish={(values) => {
                        const [start, end] = values.date_range ?? [];

                        setFilters({
                            action: values.action,
                            target_type: values.target_type,
                            q: values.q,
                            date_from: start ? dayjsFormat(start) : undefined,
                            date_to: end ? dayjsFormat(end) : undefined,
                        });
                        setPage(1);
                    }}
                >
                    <Form.Item name="action" label="动作">
                        <Select
                            style={{ width: 220 }}
                            placeholder="全部动作"
                            allowClear
                            showSearch
                            optionFilterProp="label"
                            options={ACTION_OPTIONS}
                        />
                    </Form.Item>

                    <Form.Item name="target_type" label="目标类型">
                        <Select
                            style={{ width: 160 }}
                            placeholder="全部类型"
                            allowClear
                            options={TARGET_TYPE_OPTIONS}
                        />
                    </Form.Item>

                    <Form.Item name="q" label="关键词">
                        <Input style={{ width: 180 }} placeholder="按动作模糊搜索" allowClear />
                    </Form.Item>

                    <Form.Item name="date_range" label="发生日期">
                        <DatePicker.RangePicker />
                    </Form.Item>

                    <Form.Item>
                        <span className="flex gap-2">
                            <Button type="primary" htmlType="submit">
                                查询
                            </Button>
                            <Button
                                onClick={() => {
                                    filterForm.resetFields();
                                    setFilters({});
                                    setPage(1);
                                }}
                            >
                                重置
                            </Button>
                        </span>
                    </Form.Item>
                </Form>
            </Card>

            <Card>
                <Table<AuditLogRow>
                    rowKey="id"
                    size="small"
                    columns={columns}
                    dataSource={rows}
                    loading={loading}
                    scroll={{ x: 'max-content' }}
                    pagination={{
                        current: page,
                        pageSize: perPage,
                        total,
                        showSizeChanger: true,
                        pageSizeOptions: [10, 20, 50, 100],
                        showTotal: (count) => `共 ${count} 条`,
                        onChange: (nextPage, nextSize) => {
                            setPage(nextPage);
                            setPerPage(nextSize);
                        },
                    }}
                />
            </Card>
        </div>
    );
}

function dayjsFormat(value: unknown): string {
    if (value && typeof value === 'object' && 'format' in value) {
        const formatter = value as { format: (pattern: string) => string };

        return formatter.format('YYYY-MM-DD');
    }

    return String(value);
}
