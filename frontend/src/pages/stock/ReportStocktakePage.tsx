import { useCallback, useEffect, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Select, Switch, Table, Tag, Typography } from 'antd';
import type { TableProps } from 'antd';
import { useNavigate } from 'react-router';
import { ApiError } from '../../api/client';
import { itemApi, reportApi } from '../../api/endpoints';
import type { ReportStocktakeRow } from '../../api/types';
import { formatDateTime, formatQuantity } from '../../lib/format';
import { DOCUMENT_STATUS_COLORS, DOCUMENT_STATUS_LABELS } from '../../lib/documents';
import { withRowKey } from '../../lib/table';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';

interface FilterValues {
    warehouse_id?: number;
    item_id?: number;
    status?: string;
    only_diff?: boolean;
    date_range?: [unknown, unknown];
}

/**
 * 盘点报表：盘点单明细行的快照、实盘与差异。
 */
export function ReportStocktakePage() {
    const { message } = App.useApp();
    const navigate = useNavigate();
    const [filterForm] = Form.useForm<FilterValues>();
    const warehouseOptions = useWarehouseOptions();
    const itemLookup = useRemoteOptions(
        (params) => itemApi.list(params),
        (row) => ({ label: `${row.sku} ${row.name}`, value: row.id }),
    );

    const [rows, setRows] = useState<ReportStocktakeRow[]>([]);
    const [loading, setLoading] = useState(false);
    const [exporting, setExporting] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        reportApi
            .stocktake({ ...filters, page, per_page: perPage })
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
    }, [filters, page, perPage, message]);

    useEffect(() => load(), [load]);

    const handleExport = async () => {
        setExporting(true);

        try {
            await reportApi.exportCsv('stocktake', filters);
            message.success('导出完成');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '导出失败');
        } finally {
            setExporting(false);
        }
    };

    const columns: TableProps<ReportStocktakeRow>['columns'] = [
        {
            title: '单号',
            dataIndex: 'doc_no',
            key: 'doc_no',
            width: 180,
            render: (docNo: string, record) => (
                <Button
                    type="link"
                    size="small"
                    onClick={() => navigate(`/stocktake/${record.document_id}`)}
                >
                    {docNo}
                </Button>
            ),
        },
        {
            title: '状态',
            dataIndex: 'status',
            key: 'status',
            width: 100,
            render: (status: ReportStocktakeRow['status'], record) => (
                <Tag color={DOCUMENT_STATUS_COLORS[status]}>
                    {record.status_label || DOCUMENT_STATUS_LABELS[status]}
                </Tag>
            ),
        },
        {
            title: '仓库编码',
            dataIndex: 'warehouse_code',
            key: 'warehouse_code',
            width: 120,
        },
        {
            title: '仓库名称',
            dataIndex: 'warehouse_name',
            key: 'warehouse_name',
            width: 160,
        },
        { title: '库位', dataIndex: 'location_code', key: 'location_code', width: 120 },
        { title: '商品编码', dataIndex: 'item_sku', key: 'item_sku', width: 140 },
        { title: '商品名称', dataIndex: 'item_name', key: 'item_name', width: 200 },
        { title: '批号', dataIndex: 'lot_no', key: 'lot_no', width: 140 },
        {
            title: '快照数量',
            dataIndex: 'snapshot_quantity',
            key: 'snapshot_quantity',
            width: 120,
            render: (value: string | null) => formatQuantity(value),
        },
        {
            title: '实盘数量',
            dataIndex: 'counted_quantity',
            key: 'counted_quantity',
            width: 120,
            render: (value: string | null) => formatQuantity(value),
        },
        {
            title: '差异',
            dataIndex: 'difference',
            key: 'difference',
            width: 120,
            render: (value: string | null) => formatQuantity(value),
        },
        {
            title: '创建时间',
            dataIndex: 'created_at',
            key: 'created_at',
            width: 180,
            render: (value: string | null) => formatDateTime(value),
        },
        {
            title: '审核时间',
            dataIndex: 'approved_at',
            key: 'approved_at',
            width: 180,
            render: (value: string | null) => formatDateTime(value),
        },
    ];

    return (
        <div className="flex flex-col gap-4">
            <Typography.Title level={4} className="!mb-0">
                盘点报表
            </Typography.Title>

            <Card>
                <div className="mb-3 flex justify-end">
                    <Button type="primary" loading={exporting} onClick={() => void handleExport()}>
                        导出 CSV
                    </Button>
                </div>

                <Form<FilterValues>
                    form={filterForm}
                    layout="inline"
                    className={FILTER_FORM_CLASS}
                    onFinish={(values) => {
                        setFilters({
                            warehouse_id: values.warehouse_id,
                            item_id: values.item_id,
                            status: values.status,
                            only_diff: values.only_diff ? 1 : undefined,
                            date_from: toDate(values.date_range?.[0]),
                            date_to: toDate(values.date_range?.[1]),
                        });
                        setPage(1);
                    }}
                >
                    <Form.Item name="warehouse_id" label="仓库">
                        <Select
                            style={{ width: 180 }}
                            placeholder="全部仓库"
                            allowClear
                            options={warehouseOptions}
                        />
                    </Form.Item>
                    <Form.Item name="item_id" label="商品">
                        <Select
                            style={{ width: 200 }}
                            placeholder="全部商品"
                            allowClear
                            showSearch
                            filterOption={false}
                            onSearch={itemLookup.search}
                            loading={itemLookup.loading}
                            options={itemLookup.options}
                        />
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
                    <Form.Item name="only_diff" label="仅看差异" valuePropName="checked">
                        <Switch />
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
                <Table<ReportStocktakeRow>
                    rowKey="__rowKey"
                    size="small"
                    columns={columns}
                    dataSource={withRowKey(rows)}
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

function toDate(value: unknown): string | undefined {
    if (value && typeof value === 'object' && 'format' in value) {
        return (value as { format: (pattern: string) => string }).format('YYYY-MM-DD');
    }

    return undefined;
}
