import { useCallback, useEffect, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Select, Switch, Table } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { itemApi, itemCategoryApi, reportApi } from '../../api/endpoints';
import type { ReportBalanceRow } from '../../api/types';
import { formatQuantity } from '../../lib/format';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';

interface FilterValues {
    warehouse_id?: number;
    category_id?: number;
    item_id?: number;
    q?: string;
    expiry_before?: unknown;
    hide_zero?: boolean;
}

/**
 * 库存余额报表：按仓库 + 商品 + 批次汇总。
 */
export function ReportBalancePage() {
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<FilterValues>();
    const warehouseOptions = useWarehouseOptions();
    const itemLookup = useRemoteOptions(
        (params) => itemApi.list(params),
        (row) => ({ label: `${row.sku} ${row.name}`, value: row.id }),
    );
    const [categories, setCategories] = useState<{ label: string; value: number }[]>([]);

    const [rows, setRows] = useState<ReportBalanceRow[]>([]);
    const [loading, setLoading] = useState(false);
    const [exporting, setExporting] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});

    useEffect(() => {
        let cancelled = false;

        itemCategoryApi
            .list({ per_page: 100 })
            .then((result) => {
                if (!cancelled) {
                    setCategories(
                        result.data.map((category) => ({
                            label: category.name,
                            value: category.id,
                        })),
                    );
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setCategories([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, []);

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        reportApi
            .balance({ ...filters, page, per_page: perPage })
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
            await reportApi.exportCsv('balance', filters);
            message.success('导出完成');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '导出失败');
        } finally {
            setExporting(false);
        }
    };

    const columns: TableProps<ReportBalanceRow>['columns'] = [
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
        { title: '商品编码', dataIndex: 'item_sku', key: 'item_sku', width: 140 },
        { title: '商品名称', dataIndex: 'item_name', key: 'item_name', width: 200 },
        { title: '单位', dataIndex: 'unit', key: 'unit', width: 80 },
        { title: '批号', dataIndex: 'lot_no', key: 'lot_no', width: 140 },
        {
            title: '有效期',
            dataIndex: 'expiry_date',
            key: 'expiry_date',
            width: 120,
            render: (value: string | null) => value ?? '—',
        },
        {
            title: '库位数',
            dataIndex: 'location_count',
            key: 'location_count',
            width: 100,
        },
        {
            title: '数量',
            dataIndex: 'quantity',
            key: 'quantity',
            width: 120,
            render: (value: string) => formatQuantity(value),
        },
    ];

    return (
        <div className="flex flex-col gap-4">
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
                    initialValues={{ hide_zero: true }}
                    onFinish={(values) => {
                        setFilters({
                            warehouse_id: values.warehouse_id,
                            category_id: values.category_id,
                            item_id: values.item_id,
                            q: values.q,
                            expiry_before:
                                values.expiry_before &&
                                typeof values.expiry_before === 'object' &&
                                'format' in values.expiry_before
                                    ? (values.expiry_before as { format: (p: string) => string }).format(
                                          'YYYY-MM-DD',
                                      )
                                    : undefined,
                            hide_zero: values.hide_zero ? undefined : 0,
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
                    <Form.Item name="category_id" label="分类">
                        <Select
                            style={{ width: 160 }}
                            placeholder="全部分类"
                            allowClear
                            options={categories}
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
                    <Form.Item name="expiry_before" label="有效期早于">
                        <DatePicker />
                    </Form.Item>
                    <Form.Item name="hide_zero" label="隐藏零库存" valuePropName="checked">
                        <Switch />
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
                <Table<ReportBalanceRow>
                    rowKey={(record) => `${record.warehouse_id}-${record.item_id}-${record.lot_id}`}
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
