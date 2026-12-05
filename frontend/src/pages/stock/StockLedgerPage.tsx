import { useCallback, useEffect, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Input, Select, Table } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { itemApi, stockApi } from '../../api/endpoints';
import type { StockTransaction } from '../../api/types';
import { formatDateTime, formatQuantity } from '../../lib/format';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';

interface FilterValues {
    warehouse_id?: number;
    item_id?: number;
    document_id?: number;
    date_range?: [unknown, unknown];
}

function toDate(value: unknown): string | undefined {
    if (value && typeof value === 'object' && 'format' in value) {
        return (value as { format: (pattern: string) => string }).format('YYYY-MM-DD');
    }

    return undefined;
}

/**
 * 库存流水：每一条库存变动记录。
 */
export function StockLedgerPage() {
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<FilterValues>();
    const warehouseOptions = useWarehouseOptions();
    const itemLookup = useRemoteOptions(
        (params) => itemApi.list(params),
        (row) => ({ label: `${row.sku} ${row.name}`, value: row.id }),
    );

    const [rows, setRows] = useState<StockTransaction[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        stockApi
            .ledger({ ...filters, page, per_page: perPage })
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

    const columns: TableProps<StockTransaction>['columns'] = [
        {
            title: '时间',
            dataIndex: 'created_at',
            key: 'created_at',
            width: 180,
            render: (value: string) => formatDateTime(value),
        },
        {
            title: '仓库',
            key: 'warehouse',
            width: 180,
            render: (_, record) =>
                record.warehouse ? `${record.warehouse.code} ${record.warehouse.name}` : '—',
        },
        {
            title: '库位',
            key: 'location',
            width: 120,
            render: (_, record) => record.location?.code ?? '—',
        },
        {
            title: '商品编码',
            key: 'item_sku',
            width: 140,
            render: (_, record) => record.item?.sku ?? '—',
        },
        {
            title: '商品名称',
            key: 'item_name',
            width: 200,
            render: (_, record) => record.item?.name ?? '—',
        },
        {
            title: '批号',
            key: 'lot_no',
            width: 140,
            render: (_, record) => record.lot?.lot_no ?? '—',
        },
        {
            title: '单号',
            key: 'doc_no',
            width: 170,
            render: (_, record) => record.document?.doc_no ?? '—',
        },
        {
            title: '单据类型',
            key: 'doc_type',
            width: 110,
            render: (_, record) => record.document?.doc_type ?? '—',
        },
        {
            title: '变动前',
            dataIndex: 'quantity_before',
            key: 'quantity_before',
            width: 110,
            render: (value: string) => formatQuantity(value),
        },
        {
            title: '变动',
            dataIndex: 'quantity_change',
            key: 'quantity_change',
            width: 110,
            render: (value: string) => formatQuantity(value),
        },
        {
            title: '变动后',
            dataIndex: 'quantity_after',
            key: 'quantity_after',
            width: 110,
            render: (value: string) => formatQuantity(value),
        },
        {
            title: '操作人',
            key: 'operator',
            width: 120,
            render: (_, record) => record.operator?.name ?? '—',
        },
    ];

    return (
        <div className="flex flex-col gap-4">
            <Card>
                <Form<FilterValues>
                    form={filterForm}
                    layout="inline"
                    className={FILTER_FORM_CLASS}
                    onFinish={(values) => {
                        setFilters({
                            warehouse_id: values.warehouse_id,
                            item_id: values.item_id,
                            document_id: values.document_id,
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
                    <Form.Item name="document_id" label="单据 ID">
                        <Input style={{ width: 140 }} placeholder="单据 ID" allowClear />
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
                <Table<StockTransaction>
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
