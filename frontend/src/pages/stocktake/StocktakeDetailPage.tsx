import { useCallback, useEffect, useMemo, useState } from 'react';
import {
    App,
    Button,
    Card,
    Descriptions,
    InputNumber,
    Popconfirm,
    Result,
    Space,
    Table,
    Tag,
    Typography,
} from 'antd';
import type { TableProps } from 'antd';
import { useNavigate, useParams } from 'react-router';
import { ApiError } from '../../api/client';
import { documentApi, stocktakeApi } from '../../api/endpoints';
import type { Document, DocumentLine } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime, formatQuantity } from '../../lib/format';
import { DOCUMENT_STATUS_COLORS, DOCUMENT_STATUS_LABELS } from '../../lib/documents';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { scopeSummary } from '../../lib/stocktake';

/**
 * 盘点单详情：录入实盘数量、审核与作废。
 */
export function StocktakeDetailPage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const { id } = useParams();
    const documentId = Number(id);

    const [document, setDocument] = useState<Document | null>(null);
    const [counted, setCounted] = useState<Record<number, number | null>>({});
    const [loading, setLoading] = useState(true);
    const [notFound, setNotFound] = useState(false);
    const [acting, setActing] = useState(false);
    const [saving, setSaving] = useState(false);

    const load = useCallback(async () => {
        setLoading(true);

        try {
            const result = await documentApi.show(documentId);
            setDocument(result.document);
            setNotFound(false);
        } catch (error) {
            if (error instanceof ApiError && error.status === 404) {
                setNotFound(true);
            } else {
                message.error(error instanceof ApiError ? error.message : '加载失败，请稍后重试');
            }
        } finally {
            setLoading(false);
        }
    }, [documentId, message]);

    useEffect(() => {
        void load();
    }, [load]);

    // 以服务端返回的数量为基准，避免本地残留旧值。
    useEffect(() => {
        if (!document) {
            return;
        }

        const next: Record<number, number | null> = {};

        for (const line of document.lines ?? []) {
            next[line.id] = line.counted_quantity === null ? null : Number(line.counted_quantity);
        }

        setCounted(next);
    }, [document]);

    const canUpdate = hasPermission(permission(PERMISSION_PREFIX.stocktake, 'update'));
    const canApprove = hasPermission(permission(PERMISSION_PREFIX.stocktake, 'approve'));
    const canVoid = hasPermission(permission(PERMISSION_PREFIX.stocktake, 'void'));

    const editable = document?.status === 'draft' || document?.status === 'counting';
    const canCount = canUpdate && editable;
    const isBlind = document?.is_blind ?? false;
    // 盲盘只在审核前隐藏快照数量与差异；审核后接口才会返回这些值。
    const hideSnapshot = isBlind && document?.status !== 'approved';

    const lines = document?.lines ?? [];
    const uncounted = lines.filter((line) => line.counted_quantity === null).length;

    const handleSaveCounts = async () => {
        if (!document) {
            return;
        }

        const counts = lines
            .filter((line) => counted[line.id] !== null && counted[line.id] !== undefined)
            .map((line) => ({ line_id: line.id, counted_quantity: counted[line.id] as number }));

        if (counts.length === 0) {
            message.warning('请先录入实盘数量');
            return;
        }

        setSaving(true);

        try {
            const result = await stocktakeApi.saveCounts(document.id, counts);

            setDocument(result.document);
            message.success('实盘数量已保存');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '保存失败');
        } finally {
            setSaving(false);
        }
    };

    const handleApprove = async () => {
        if (!document) {
            return;
        }

        setActing(true);

        try {
            const result = await stocktakeApi.approve(document.id);

            setDocument(result.document);
            message.success('盘点单已审核');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '审核失败');
        } finally {
            setActing(false);
        }
    };

    const handleVoid = async () => {
        if (!document) {
            return;
        }

        setActing(true);

        try {
            const result = await documentApi.void(document.id);

            setDocument(result.document);
            message.success('盘点单已作废');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '作废失败');
        } finally {
            setActing(false);
        }
    };

    const lineColumns: TableProps<DocumentLine>['columns'] = useMemo(() => {
        const columns: TableProps<DocumentLine>['columns'] = [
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
                title: '库位',
                key: 'location',
                width: 120,
                render: (_, record) => record.location?.code ?? '—',
            },
            {
                title: '有效期',
                key: 'expiry_date',
                width: 120,
                render: (_, record) => record.lot?.expiry_date ?? '—',
            },
        ];

        // 盲盘在审核前不显示快照数量与差异，避免录入人员看到系统数量。
        if (!hideSnapshot) {
            columns.push({
                title: '快照数量',
                dataIndex: 'snapshot_quantity',
                key: 'snapshot_quantity',
                width: 120,
                render: (value: string | null) => formatQuantity(value),
            });
        }

        columns.push({
            title: '实盘数量',
            key: 'counted_quantity',
            width: 160,
            render: (_, record) =>
                canCount ? (
                    <InputNumber
                        size="small"
                        style={{ width: 120 }}
                        min={0}
                        precision={3}
                        value={counted[record.id] ?? null}
                        onChange={(value) =>
                            setCounted((previous) => ({
                                ...previous,
                                [record.id]: value === null ? null : Number(value),
                            }))
                        }
                    />
                ) : (
                    formatQuantity(record.counted_quantity)
                ),
        });

        if (!hideSnapshot) {
            columns.push({
                title: '差异',
                key: 'difference',
                width: 120,
                render: (_, record) => {
                    const value = counted[record.id];

                    if (value === null || value === undefined) {
                        return '—';
                    }

                    return formatQuantity(
                        String(Math.round((value - Number(record.snapshot_quantity ?? 0)) * 1000) / 1000),
                    );
                },
            });
        }

        return columns;
    }, [canCount, counted, hideSnapshot]);

    if (!Number.isInteger(documentId) || documentId <= 0) {
        return (
            <Result
                status="404"
                title="单据不存在"
                subTitle="单据编号无效。"
                extra={
                    <Button type="primary" onClick={() => navigate('/stocktake')}>
                        返回列表
                    </Button>
                }
            />
        );
    }

    if (notFound) {
        return (
            <Result
                status="404"
                title="单据不存在"
                subTitle="该盘点单可能已被删除，或你没有查看权限。"
                extra={
                    <Button type="primary" onClick={() => navigate('/stocktake')}>
                        返回列表
                    </Button>
                }
            />
        );
    }

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Space>
                    <Button onClick={() => navigate('/stocktake')}>返回列表</Button>
                    <Typography.Title level={4} className="!mb-0">
                        盘点单详情
                    </Typography.Title>
                    {document && (
                        <Tag color={DOCUMENT_STATUS_COLORS[document.status]}>
                            {document.status_label || DOCUMENT_STATUS_LABELS[document.status]}
                        </Tag>
                    )}
                </Space>

                <Space>
                    {document && canCount && (
                        <Button type="primary" loading={saving} onClick={() => void handleSaveCounts()}>
                            保存实盘
                        </Button>
                    )}
                    {document && canApprove && document.status === 'counting' && (
                        <Button loading={acting} onClick={() => void handleApprove()}>
                            审核
                        </Button>
                    )}
                    {document && canVoid && document.status === 'draft' && (
                        <Popconfirm
                            title="确认作废该盘点单？作废后不可恢复。"
                            okText="作废"
                            cancelText="取消"
                            okButtonProps={{ danger: true }}
                            onConfirm={() => void handleVoid()}
                        >
                            <Button danger loading={acting}>
                                作废草稿
                            </Button>
                        </Popconfirm>
                    )}
                </Space>
            </div>

            <Card title="盘点信息" loading={loading}>
                {document && (
                    <Descriptions column={{ xs: 1, sm: 2, lg: 3 }} size="small" bordered>
                        <Descriptions.Item label="单号">{document.doc_no}</Descriptions.Item>
                        <Descriptions.Item label="状态">
                            {document.status_label || DOCUMENT_STATUS_LABELS[document.status]}
                        </Descriptions.Item>
                        <Descriptions.Item label="仓库">
                            {document.warehouse
                                ? `${document.warehouse.code} ${document.warehouse.name}`
                                : '—'}
                        </Descriptions.Item>
                        <Descriptions.Item label="盘点范围">{scopeSummary(document)}</Descriptions.Item>
                        <Descriptions.Item label="盲盘">{document.is_blind ? '是' : '否'}</Descriptions.Item>
                        <Descriptions.Item label="未录入行数">{uncounted} 行</Descriptions.Item>
                        {document.scope_type === 'moved' && (
                            <>
                                <Descriptions.Item label="动碰起始">
                                    {formatDateTime(document.moved_from)}
                                </Descriptions.Item>
                                <Descriptions.Item label="动碰结束">
                                    {formatDateTime(document.moved_to)}
                                </Descriptions.Item>
                            </>
                        )}
                        <Descriptions.Item label="创建人">
                            {document.creator?.name ?? '—'}
                        </Descriptions.Item>
                        <Descriptions.Item label="创建时间">
                            {formatDateTime(document.created_at)}
                        </Descriptions.Item>
                        <Descriptions.Item label="审核人">
                            {document.approver?.name ?? '—'}
                        </Descriptions.Item>
                        <Descriptions.Item label="审核时间">
                            {formatDateTime(document.approved_at)}
                        </Descriptions.Item>
                        <Descriptions.Item label="备注" span={3}>
                            {document.remark ?? '—'}
                        </Descriptions.Item>
                    </Descriptions>
                )}
            </Card>

            <Card
                title="实盘录入"
                extra={
                    canCount ? (
                        <Typography.Text type="secondary">
                            实盘数量可分多次保存；清空已录入的数量不会提交，需要清零请填写 0。
                        </Typography.Text>
                    ) : null
                }
            >
                <Table<DocumentLine>
                    rowKey="id"
                    size="small"
                    columns={lineColumns}
                    dataSource={lines}
                    loading={loading}
                    pagination={false}
                    scroll={{ x: 'max-content' }}
                />
            </Card>

            {document && document.generated_documents && document.generated_documents.length > 0 && (
                <Card title="生成的子单据">
                    <Table
                        rowKey="id"
                        size="small"
                        pagination={false}
                        dataSource={document.generated_documents}
                        columns={[
                            {
                                title: '单号',
                                dataIndex: 'doc_no',
                                key: 'doc_no',
                                render: (docNo: string, record) => (
                                    <Button
                                        type="link"
                                        size="small"
                                        onClick={() =>
                                            navigate(
                                                record.doc_type === 'inbound'
                                                    ? `/inbound/orders/${record.id}`
                                                    : `/outbound/orders/${record.id}`,
                                            )
                                        }
                                    >
                                        {docNo}
                                    </Button>
                                ),
                            },
                            {
                                title: '类型',
                                dataIndex: 'doc_type',
                                key: 'doc_type',
                                render: (docType: string) => (docType === 'inbound' ? '盘盈入库单' : '盘亏出库单'),
                            },
                            { title: '状态', dataIndex: 'status_label', key: 'status_label' },
                        ]}
                    />
                </Card>
            )}
        </div>
    );
}
