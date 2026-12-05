import { useCallback, useEffect, useMemo, useState } from 'react';
import { App, Button, DatePicker, Form, Input, Select, Space, Table } from 'antd';
import type { TableProps } from 'antd';
import { useNavigate } from 'react-router';
import { ApiError } from '../../api/client';
import { documentApi, transferApi } from '../../api/endpoints';
import type { Document } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime } from '../../lib/format';
import { DOCUMENT_STATUS_COLORS, DOCUMENT_STATUS_LABELS } from '../../lib/documents';
import type { DocumentTypeConfig } from '../../lib/documents';
import { permission } from '../../lib/permissions';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import { usePartnerOptions } from '../../hooks/usePartnerOptions';
import { FILTER_FORM_CLASS } from '../../lib/form';

export interface DocumentListPageProps {
    config: DocumentTypeConfig;
}

interface FilterValues {
    q?: string;
    status?: string;
    warehouse_id?: number;
    biz_type?: string;
    partner_id?: number;
    is_opening?: number;
    date_range?: [unknown, unknown];
}

/**
 * 单据列表页（入库 / 出库 / 移库 / 调拨共用）。
 */
export function DocumentListPage({ config }: DocumentListPageProps) {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const [filterForm] = Form.useForm<FilterValues>();

    const [rows, setRows] = useState<Document[]>([]);
    const [loading, setLoading] = useState(false);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(20);
    const [total, setTotal] = useState(0);
    const [filters, setFilters] = useState<Record<string, unknown>>({});
    const [reloadToken, setReloadToken] = useState(0);

    const warehouseOptions = useWarehouseOptions();
    const partnerOptions = usePartnerOptions();

    const reload = useCallback(() => setReloadToken((token) => token + 1), []);

    useEffect(() => {
        let cancelled = false;

        setLoading(true);

        documentApi
            .list({ doc_type: config.docType, ...filters, page, per_page: perPage })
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
    }, [config.docType, filters, page, perPage, reloadToken, message]);

    const canApprove = hasPermission(permission(config.permissionPrefix, 'approve'));
    const canVoid = hasPermission(permission(config.permissionPrefix, 'void'));
    const canUpdate = hasPermission(permission(config.permissionPrefix, 'update'));

    const handleApprove = async (record: Document) => {
        try {
            if (config.useTransferApi) {
                await transferApi.approve(record.id);
            } else {
                await documentApi.approve(record.id);
            }

            message.success(`${config.title}已审核`);
            reload();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '审核失败');
        }
    };

    const handleVoid = async (record: Document) => {
        try {
            if (config.useTransferApi) {
                await transferApi.void(record.id);
            } else {
                await documentApi.void(record.id);
            }

            message.success(`${config.title}已作废`);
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
                    <Button type="link" size="small" onClick={() => navigate(`${config.basePath}/${record.id}`)}>
                        {docNo}
                    </Button>
                ),
            },
            ...(config.bizTypes.length > 0
                ? [
                      {
                          title: '业务类型',
                          dataIndex: 'biz_type_label',
                          key: 'biz_type_label',
                          width: 120,
                          render: (value: string | null) => value ?? '—',
                      },
                  ]
                : []),
            {
                title: '仓库',
                key: 'warehouse',
                width: 180,
                render: (_, record) =>
                    record.warehouse ? `${record.warehouse.code} ${record.warehouse.name}` : '—',
            },
            ...(config.needTargetWarehouse
                ? [
                      {
                          title: '目标仓库',
                          key: 'target_warehouse',
                          width: 180,
                          render: (_: unknown, record: Document) =>
                              record.target_warehouse
                                  ? `${record.target_warehouse.code} ${record.target_warehouse.name}`
                                  : '—',
                      },
                  ]
                : []),
            ...(config.bizTypes.length > 0
                ? [
                      {
                          title: '往来单位',
                          key: 'partner',
                          width: 180,
                          render: (_: unknown, record: Document) => record.partner?.name ?? '—',
                      },
                  ]
                : []),
            {
                title: '状态',
                dataIndex: 'status',
                key: 'status',
                width: 100,
                render: (status: Document['status'], record) => (
                    <span className={`ant-tag ant-tag-${DOCUMENT_STATUS_COLORS[status]}`}>
                        {record.status_label || DOCUMENT_STATUS_LABELS[status]}
                    </span>
                ),
            },
            ...(config.showOpening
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
                title: '创建人',
                key: 'creator',
                width: 120,
                render: (_, record) => record.creator?.name ?? '—',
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
                width: 220,
                render: (_, record) => (
                    <Space size="small">
                        <Button type="link" size="small" onClick={() => navigate(`${config.basePath}/${record.id}`)}>
                            查看
                        </Button>
                        {canUpdate && !config.useTransferApi && record.status === 'draft' && (
                            <Button
                                type="link"
                                size="small"
                                onClick={() => navigate(`${config.basePath}/${record.id}/edit`)}
                            >
                                编辑
                            </Button>
                        )}
                        {canApprove && record.status === 'draft' && (
                            <Button type="link" size="small" onClick={() => void handleApprove(record)}>
                                审核
                            </Button>
                        )}
                        {canVoid && record.status !== 'voided' && (
                            <Button type="link" size="small" danger onClick={() => void handleVoid(record)}>
                                作废
                            </Button>
                        )}
                    </Space>
                ),
            },
        ],
        [
            canApprove,
            canUpdate,
            canVoid,
            config.basePath,
            config.bizTypes.length,
            config.needTargetWarehouse,
            config.showOpening,
            config.title,
            navigate,
        ],
    );

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div />
                {hasPermission(permission(config.permissionPrefix, 'create')) && (
                    <Button type="primary" onClick={() => navigate(`${config.basePath}/new`)}>
                        新建{config.title}
                    </Button>
                )}
            </div>

            <Form<FilterValues>
                form={filterForm}
                layout="inline"
                onFinish={(values) => {
                    const [start, end] = values.date_range ?? [];
                    const { date_range: _ignored, ...rest } = values;

                    setFilters({
                        ...rest,
                        date_from: start ? dayjsFormat(start) : undefined,
                        date_to: end ? dayjsFormat(end) : undefined,
                    });
                    setPage(1);
                }}
                className={`rounded-lg bg-white !p-3 ${FILTER_FORM_CLASS}`}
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

                {config.bizTypes.length > 0 && (
                    <Form.Item name="biz_type" label="业务类型">
                        <Select
                            style={{ width: 160 }}
                            placeholder="全部类型"
                            allowClear
                            options={config.bizTypes.map((item) => ({
                                value: item.value,
                                label: item.label,
                            }))}
                        />
                    </Form.Item>
                )}

                {config.bizTypes.length > 0 && (
                    <Form.Item name="partner_id" label="往来单位">
                        <Select
                            style={{ width: 180 }}
                            placeholder="全部单位"
                            allowClear
                            showSearch
                            optionFilterProp="label"
                            options={partnerOptions}
                        />
                    </Form.Item>
                )}

                <Form.Item name="date_range" label="创建日期">
                    <DatePicker.RangePicker />
                </Form.Item>

                {config.showOpening && (
                    <Form.Item name="is_opening" label="期初">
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

                <Form.Item>
                    <Space>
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
                    </Space>
                </Form.Item>
            </Form>

            <div className="rounded-lg bg-white">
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
            </div>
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
