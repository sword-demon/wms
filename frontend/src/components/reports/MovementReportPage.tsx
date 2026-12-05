import { useCallback, useEffect, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Select, Table, Typography } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { itemApi, reportApi } from '../../api/endpoints';
import type { ReportMovementRow } from '../../api/types';
import type { ReportKind } from '../../api/endpoints';
import { formatDateTime, formatQuantity } from '../../lib/format';
import { withRowKey } from '../../lib/table';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';
import type { BizTypeOption } from '../../lib/documents';

export interface MovementReportPageProps {
    kind: Extract<ReportKind, 'inbound' | 'outbound'>;
    title: string;
    bizTypes: BizTypeOption[];
}

interface FilterValues {
    warehouse_id?: number;
    item_id?: number;
    biz_type?: string;
    is_opening?: boolean;
    date_range?: [unknown, unknown];
}

function toDate(value: unknown): string | undefined {
    if (value && typeof value === 'object' && 'format' in value) {
        return (value as { format: (pattern: string) => string }).format('YYYY-MM-DD');
    }

    return undefined;
}

/**
 * 出入库报表：已审核单据产生的库存流水汇总。
 */
export function MovementReportPage({ kind, title, bizTypes }: MovementReportPageProps) {
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<FilterValues>();
    const warehouseOptions = useWarehouseOptions();
    const itemLookup = useRemoteOptions(
        (params) => itemApi.list(params),
        (row) => ({ label: `${row.sku} ${row.name}`, value: row.id }),
    );

    const [rows, setRows] = useState<ReportMovementRow[]>([]);
    const [loading, setLoading] = useState(false);
    const [exporting, setExporting] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        const request =
            kind === 'inbound'
                ? reportApi.inbound({ ...filters, page, per_page: perPage })
                : reportApi.outbound({ ...filters, page, per_page: perPage });

        request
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
    }, [filters, kind, page, perPage, message]);

    useEffect(() => load(), [load]);

    const handleExport = async () => {
        setExporting(true);

        try {
            await reportApi.exportCsv(kind, filters);
            message.success('导出完成');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '导出失败');
        } finally {
            setExporting(false);
        }
    };

    const columns: TableProps<ReportMovementRow>['columns'] = [
        {
            title: '时间',
            dataIndex: 'occurred_at',
            key: 'occurred_at',
            width: 180,
            render: (value: string) => formatDateTime(value),
        },
        { title: '单号', dataIndex: 'doc_no', key: 'doc_no', width: 180 },
        {
            title: '业务类型',
            dataIndex: 'biz_type',
            key: 'biz_type',
            width: 130,
            render: (value: string | null) =>
                bizTypes.find((item) => item.value === value)?.label ?? value ?? '—',
        },
        ...(kind === 'inbound'
            ? [
                  {
                      title: '期初',
                      dataIndex: 'is_opening',
                      key: 'is_opening',
                      width: 80,
                      render: (value: boolean) => (value ? '是' : '否'),
                  },
              ]
            : []),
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
            title: '数量',
            dataIndex: 'quantity',
            key: 'quantity',
            width: 120,
            render: (value: string) => formatQuantity(value),
        },
    ];

    return (
        <div className="flex flex-col gap-4">
            <Typography.Title level={4} className="!mb-0">
                {title}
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
                            biz_type: values.biz_type,
                            is_opening: values.is_opening,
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
                    <Form.Item name="biz_type" label="业务类型">
                        <Select
                            style={{ width: 160 }}
                            placeholder="全部类型"
                            allowClear
                            options={bizTypes.map((item) => ({
                                value: item.value,
                                label: item.label,
                            }))}
                        />
                    </Form.Item>
                    {kind === 'inbound' && (
                        <Form.Item name="is_opening" label="仅期初">
                            <Select
                                style={{ width: 120 }}
                                placeholder="全部"
                                allowClear
                                options={[
                                    { label: '是', value: 1 },
                                    { label: '否', value: 0 },
                                ]}
                            />
                        </Form.Item>
                    )}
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
                <Table<ReportMovementRow>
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
