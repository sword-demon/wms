import { useCallback, useEffect, useState } from 'react';
import { App, Button, Card, Form, Select, Table } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { stockApi } from '../../api/endpoints';
import type { DocumentLine, InTransitRow } from '../../api/types';
import { formatDateTime, formatQuantity } from '../../lib/format';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';

/**
 * 在途库存：调拨出库已审核、调拨入库未审核的部分。
 */
export function InTransitPage() {
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<{ warehouse_id?: number }>();
    const warehouseOptions = useWarehouseOptions();

    const [rows, setRows] = useState<InTransitRow[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        stockApi
            .inTransit({ ...filters, page, per_page: perPage })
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

    const lineColumns: TableProps<DocumentLine>['columns'] = [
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
        { title: '批号', key: 'lot_no', width: 140, render: (_, record) => record.lot?.lot_no ?? '—' },
        {
            title: '发出库位',
            key: 'location',
            width: 140,
            render: (_, record) => record.location?.code ?? '—',
        },
        {
            title: '数量',
            dataIndex: 'quantity',
            key: 'quantity',
            width: 110,
            render: (value: string) => formatQuantity(value),
        },
    ];

    const columns: TableProps<InTransitRow>['columns'] = [
        {
            title: '调拨单号',
            dataIndex: 'transfer_no',
            key: 'transfer_no',
            width: 180,
        },
        {
            title: '来源仓库',
            key: 'source_warehouse',
            width: 200,
            render: (_, record) =>
                `${record.source_warehouse.code} ${record.source_warehouse.name}`,
        },
        {
            title: '目标仓库',
            key: 'target_warehouse',
            width: 200,
            render: (_, record) =>
                record.target_warehouse
                    ? `${record.target_warehouse.code} ${record.target_warehouse.name}`
                    : '—',
        },
        {
            title: '调拨出库单',
            dataIndex: 'outbound_doc_no',
            key: 'outbound_doc_no',
            width: 180,
            render: (value: string | null) => value ?? '—',
        },
        {
            title: '调拨入库单',
            dataIndex: 'inbound_doc_no',
            key: 'inbound_doc_no',
            width: 180,
            render: (value: string | null) => value ?? '—',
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
            <Card>
                <Form<{ warehouse_id?: number }>
                    form={filterForm}
                    layout="inline"
                    className={FILTER_FORM_CLASS}
                    onFinish={(values) => {
                        setFilters({ warehouse_id: values.warehouse_id });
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
                <Table<InTransitRow>
                    rowKey="transfer_id"
                    size="small"
                    columns={columns}
                    dataSource={rows}
                    loading={loading}
                    scroll={{ x: 'max-content' }}
                    expandable={{
                        expandedRowRender: (record) => (
                            <Table<DocumentLine>
                                rowKey="id"
                                size="small"
                                columns={lineColumns}
                                dataSource={record.lines}
                                pagination={false}
                            />
                        ),
                    }}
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
