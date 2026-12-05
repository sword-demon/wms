import { useCallback, useEffect, useMemo, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Input, Popconfirm, Select, Space, Table, Tag, Typography } from 'antd';
import type { TableProps } from 'antd';
import { useNavigate } from 'react-router';
import { ApiError } from '../../api/client';
import { documentApi } from '../../api/endpoints';
import type { Document } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime } from '../../lib/format';
import { DOCUMENT_STATUS_COLORS, DOCUMENT_STATUS_LABELS } from '../../lib/documents';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { scopeSummary } from '../../lib/stocktake';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';

interface FilterValues {
    q?: string;
    status?: string;
    warehouse_id?: number;
    date_range?: [unknown, unknown];
}

/**
 * 盘点单列表：范围在创建时确定，之后只能录入实盘数量与审核。
 */
export function StocktakePage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const [filterForm] = Form.useForm<FilterValues>();
    const warehouseOptions = useWarehouseOptions();

    const [rows, setRows] = useState<Document[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});
    const [reloadToken, setReloadToken] = useState(0);

    const reload = useCallback(() => setReloadToken((token) => token + 1), []);

    useEffect(() => {
        let cancelled = false;

        setLoading(true);

        documentApi
            .list({ doc_type: 'stocktake', ...filters, page, per_page: perPage })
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
    }, [filters, page, perPage, reloadToken, message]);

    const canCreate = hasPermission(permission(PERMISSION_PREFIX.stocktake, 'create'));
    const canVoid = hasPermission(permission(PERMISSION_PREFIX.stocktake, 'void'));

    const handleVoid = async (record: Document) => {
        try {
            await documentApi.void(record.id);
            message.success('盘点单已作废');
            reload();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '作废失败');
        }
    };

    const columns: TableProps<Document>['columns'] = useMemo(
        () => [
            {
                title: '单号',
                dataIndex: 'doc_no',
                key: 'doc_no',
                width: 180,
                fixed: 'left',
                render: (docNo: string, record) => (
                    <Button type="link" size="small" onClick={() => navigate(`/stocktake/${record.id}`)}>
                        {docNo}
                    </Button>
                ),
            },
            {
                title: '状态',
                dataIndex: 'status',
                key: 'status',
                width: 100,
                render: (status: Document['status'], record) => (
                    <Tag color={DOCUMENT_STATUS_COLORS[status]}>
                        {record.status_label || DOCUMENT_STATUS_LABELS[status]}
                    </Tag>
                ),
            },
            {
                title: '仓库',
                key: 'warehouse',
                width: 180,
                render: (_, record) =>
                    record.warehouse ? `${record.warehouse.code} ${record.warehouse.name}` : '—',
            },
            {
                title: '范围',
                key: 'scope',
                width: 160,
                render: (_, record) => scopeSummary(record),
            },
            {
                title: '盲盘',
                dataIndex: 'is_blind',
                key: 'is_blind',
                width: 80,
                render: (value: boolean) => (value ? '是' : '否'),
            },
            {
                title: '创建时间',
                dataIndex: 'created_at',
                key: 'created_at',
                width: 180,
                render: (value: string | null) => formatDateTime(value),
            },
            {
                title: '操作',
                key: 'action',
                fixed: 'right',
                width: 160,
                render: (_, record) => (
                    <Space size="small">
                        <Button
                            type="link"
                            size="small"
                            onClick={() => navigate(`/stocktake/${record.id}`)}
                        >
                            查看
                        </Button>
                        {canVoid && record.status === 'draft' && (
                            <Popconfirm
                                title="确认作废该盘点单？作废后不可恢复。"
                                okText="作废"
                                cancelText="取消"
                                okButtonProps={{ danger: true }}
                                onConfirm={() => void handleVoid(record)}
                            >
                                <Button type="link" size="small" danger>
                                    作废
                                </Button>
                            </Popconfirm>
                        )}
                    </Space>
                ),
            },
        ],
        [canVoid, navigate],
    );

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Typography.Text type="secondary">
                    盘点范围在创建后不可修改；审核通过后按差异自动生成盘盈入库单与盘亏出库单。
                </Typography.Text>
                {canCreate && (
                    <Button type="primary" onClick={() => navigate('/stocktake/new')}>
                        新建盘点单
                    </Button>
                )}
            </div>

            <Card>
                <Form<FilterValues>
                    form={filterForm}
                    layout="inline"
                    className={FILTER_FORM_CLASS}
                    onFinish={(values) => {
                        const [start, end] = values.date_range ?? [];

                        setFilters({
                            q: values.q,
                            status: values.status,
                            warehouse_id: values.warehouse_id,
                            date_from: start ? dayjsFormat(start) : undefined,
                            date_to: end ? dayjsFormat(end) : undefined,
                        });
                        setPage(1);
                    }}
                >
                    <Form.Item name="q" label="单号">
                        <Input style={{ width: 180 }} placeholder="按单号搜索" allowClear />
                    </Form.Item>

                    <Form.Item name="status" label="状态">
                        <Select
                            style={{ width: 140 }}
                            placeholder="全部状态"
                            allowClear
                            options={Object.entries(DOCUMENT_STATUS_LABELS).map(([value, label]) => ({
                                value,
                                label,
                            }))}
                        />
                    </Form.Item>

                    <Form.Item name="warehouse_id" label="仓库">
                        <Select
                            style={{ width: 180 }}
                            placeholder="全部仓库"
                            allowClear
                            showSearch
                            optionFilterProp="label"
                            options={warehouseOptions}
                        />
                    </Form.Item>

                    <Form.Item name="date_range" label="创建日期">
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
                <Table<Document>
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
