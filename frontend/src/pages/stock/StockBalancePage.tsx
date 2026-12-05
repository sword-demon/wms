import { useCallback, useEffect, useMemo, useState } from 'react';
import { App, Button, Card, Form, Input, Select, Space, Switch, Table, Tag } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { paramApi, stockApi } from '../../api/endpoints';
import type { StockBalance } from '../../api/types';
import { formatQuantity } from '../../lib/format';
import { FILTER_FORM_CLASS } from '../../lib/form';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';

interface FilterValues {
    warehouse_id?: number;
    q?: string;
    hide_zero?: boolean;
}

/**
 * 库存余额：默认隐藏零库存。
 */
export function StockBalancePage() {
    const { message } = App.useApp();
    const [filterForm] = Form.useForm<FilterValues>();
    const warehouseOptions = useWarehouseOptions();

    const [rows, setRows] = useState<StockBalance[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});
    const [warningDays, setWarningDays] = useState<number | null>(null);

    // 临期提示的天数取自系统参数 expiry_warning_days。
    useEffect(() => {
        let cancelled = false;

        paramApi
            .list()
            .then((result) => {
                if (cancelled) {
                    return;
                }

                const param = result.params.find((item) => item.key === 'expiry_warning_days');

                setWarningDays(typeof param?.value === 'number' ? param.value : null);
            })
            .catch(() => {
                // 参数读不到时不显示临期标记，不影响余额列表。
            });

        return () => {
            cancelled = true;
        };
    }, []);

    // 临期上限：今天加预警天数（只比到日期，与后端 whereDate 口径一致）。
    const expiryLimit = useMemo(() => {
        if (warningDays === null) {
            return null;
        }

        const date = new Date();
        date.setHours(0, 0, 0, 0);
        date.setDate(date.getDate() + warningDays);

        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');

        return `${date.getFullYear()}-${month}-${day}`;
    }, [warningDays]);

    const isExpiring = useCallback(
        (expiryDate: string): boolean => {
            if (!expiryLimit) {
                return false;
            }

            return expiryDate.slice(0, 10) <= expiryLimit;
        },
        [expiryLimit],
    );

    const load = useCallback(() => {
        let cancelled = false;

        setLoading(true);

        stockApi
            .balances({ ...filters, page, per_page: perPage })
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

    const columns: TableProps<StockBalance>['columns'] = [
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
            width: 140,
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
            title: '生产日期',
            key: 'production_date',
            width: 120,
            render: (_, record) => record.lot?.production_date ?? '—',
        },
        {
            title: '有效期',
            key: 'expiry_date',
            width: 180,
            render: (_, record) => {
                const expiryDate = record.lot?.expiry_date;

                if (!expiryDate) {
                    return '—';
                }

                if (!isExpiring(expiryDate)) {
                    return expiryDate;
                }

                return (
                    <Space size={4}>
                        {expiryDate}
                        <Tag color="warning">临期</Tag>
                    </Space>
                );
            },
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
                <Form<FilterValues>
                    form={filterForm}
                    layout="inline"
                    className={FILTER_FORM_CLASS}
                    initialValues={{ hide_zero: true }}
                    onFinish={(values) => {
                        setFilters({
                            warehouse_id: values.warehouse_id,
                            q: values.q,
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
                    <Form.Item name="q" label="商品">
                        <Input style={{ width: 180 }} placeholder="编码或名称" allowClear />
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
                <Table<StockBalance>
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
