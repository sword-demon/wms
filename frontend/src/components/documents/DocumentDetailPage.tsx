import { useCallback, useEffect, useState } from 'react';
import { App, Alert, Button, Card, Descriptions, Result, Space, Table, Tag, Typography } from 'antd';
import type { TableProps } from 'antd';
import { useNavigate } from 'react-router';
import { ApiError } from '../../api/client';
import { documentApi, stockApi, transferApi } from '../../api/endpoints';
import type { Document, DocumentLine } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime, formatQuantity } from '../../lib/format';
import { DOCUMENT_STATUS_COLORS, DOCUMENT_STATUS_LABELS } from '../../lib/documents';
import type { DocumentTypeConfig } from '../../lib/documents';
import { permission } from '../../lib/permissions';

export interface DocumentDetailPageProps {
    config: DocumentTypeConfig;
    documentId: number;
}

/**
 * 单据详情页：明细行、状态、审核与作废操作。
 */
export function DocumentDetailPage({ config, documentId }: DocumentDetailPageProps) {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();

    const [document, setDocument] = useState<Document | null>(null);
    const [loading, setLoading] = useState(true);
    const [notFound, setNotFound] = useState(false);
    const [acting, setActing] = useState(false);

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

    const handleApprove = async () => {
        if (!document) {
            return;
        }

        setActing(true);

        try {
            if (config.useTransferApi) {
                await transferApi.approve(document.id);
            } else {
                await documentApi.approve(document.id);
            }

            message.success(`${config.title}已审核`);
            await load();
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
            if (config.useTransferApi) {
                await transferApi.void(document.id);
            } else {
                await documentApi.void(document.id);
            }

            message.success(`${config.title}已作废`);
            await load();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '作废失败');
        } finally {
            setActing(false);
        }
    };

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
            width: 120,
            render: (_, record) => record.lot?.expiry_date ?? '—',
        },
        {
            title: '来源库位',
            key: 'location',
            width: 140,
            render: (_, record) => record.location?.code ?? '—',
        },
        {
            title: '目标库位',
            key: 'to_location',
            width: 140,
            render: (_, record) => record.to_location?.code ?? '—',
        },
        {
            title: '数量',
            dataIndex: 'quantity',
            key: 'quantity',
            width: 120,
            render: (value: string) => formatQuantity(value),
        },
        {
            title: '备注',
            dataIndex: 'remark',
            key: 'remark',
            width: 200,
            render: (value: string | null) => value ?? '—',
        },
        ...(config.docType === 'outbound' ? [{
            title: '库存预占',
            key: 'reservation',
            width: 130,
            render: (_: unknown, record: DocumentLine) => (
                <Space direction="vertical" size={2}>
                    {(record.reservations ?? []).map((reservation) => (
                        <Tag key={reservation.id} color={reservation.status === 'active' ? 'blue' : 'default'}>
                            {reservation.quantity} / {reservation.status} / {formatDateTime(reservation.expires_at)}
                        </Tag>
                    ))}
                    {document?.status === 'draft' && canUpdate && !record.reservations?.some((reservation) => reservation.status === 'active') && (
                        <Button size="small" loading={acting}
                            onClick={() => void handleReserve(record)}>按明细数量预占</Button>
                    )}
                </Space>
            ),
        }] : []),
    ];

    const handleReserve = async (line: DocumentLine) => {
        if (!line.quantity) {
            return;
        }

        setActing(true);

        try {
            await stockApi.reserve({
                document_line_id: line.id,
                quantity: line.quantity,
                idempotency_key: `outbound-line-${line.id}-${crypto.randomUUID()}`,
            });
            message.success('库存已预占，预占有有效期');
            await load();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '库存预占失败');
        } finally {
            setActing(false);
        }
    };

    if (notFound) {
        return (
            <Result
                status="404"
                title="单据不存在"
                subTitle="该单据可能已被删除，或你没有查看权限。"
                extra={
                    <Button type="primary" onClick={() => navigate(config.basePath)}>
                        返回列表
                    </Button>
                }
            />
        );
    }

    const canApprove = hasPermission(permission(config.permissionPrefix, 'approve'));
    const canVoid = hasPermission(permission(config.permissionPrefix, 'void'));
    const canUpdate = hasPermission(permission(config.permissionPrefix, 'update'));

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Space>
                    <Button onClick={() => navigate(config.basePath)}>返回列表</Button>
                    <Typography.Title level={4} className="!mb-0">
                        {config.title}详情
                    </Typography.Title>
                    {document && (
                        <Tag color={DOCUMENT_STATUS_COLORS[document.status]}>
                            {document.status_label || DOCUMENT_STATUS_LABELS[document.status]}
                        </Tag>
                    )}
                </Space>

                <Space>
                    {document && canUpdate && !config.useTransferApi && document.status === 'draft' && (
                        <Button onClick={() => navigate(`${config.basePath}/${document.id}/edit`)}>
                            编辑
                        </Button>
                    )}
                    {document && canApprove && document.status === 'draft' && (
                        <Button type="primary" loading={acting} onClick={() => void handleApprove()}>
                            审核
                        </Button>
                    )}
                    {document && canVoid && document.status !== 'voided' && (
                        <Button danger loading={acting} onClick={() => void handleVoid()}>
                            作废
                        </Button>
                    )}
                </Space>
            </div>

            <Card title="单据信息" loading={loading}>
                {document && document.doc_type !== config.docType && (
                    <Alert
                        className="!mb-3"
                        type="warning"
                        showIcon
                        title={`该单据的类型是「${document.doc_type_label}」，与当前页面（${config.title}）不一致`}
                    />
                )}

                {document && (
                    <Descriptions column={{ xs: 1, sm: 2, lg: 3 }} size="small" bordered>
                        <Descriptions.Item label="单号">{document.doc_no}</Descriptions.Item>
                        <Descriptions.Item label="单据类型">
                            {document.doc_type_label}
                        </Descriptions.Item>
                        {config.bizTypes.length > 0 && (
                            <Descriptions.Item label="业务类型">
                                {document.biz_type_label ?? '—'}
                            </Descriptions.Item>
                        )}
                        <Descriptions.Item label="仓库">
                            {document.warehouse
                                ? `${document.warehouse.code} ${document.warehouse.name}`
                                : '—'}
                        </Descriptions.Item>
                        {config.needTargetWarehouse && (
                            <Descriptions.Item label="目标仓库">
                                {document.target_warehouse
                                    ? `${document.target_warehouse.code} ${document.target_warehouse.name}`
                                    : '—'}
                            </Descriptions.Item>
                        )}
                        {config.bizTypes.length > 0 && (
                            <Descriptions.Item label="往来单位">
                                {document.partner?.name ?? '—'}
                            </Descriptions.Item>
                        )}
                        {config.showOpening && (
                            <Descriptions.Item label="是否期初">
                                {document.is_opening ? '是' : '否'}
                            </Descriptions.Item>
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
                        <Descriptions.Item label="作废人">
                            {document.voider?.name ?? '—'}
                        </Descriptions.Item>
                        <Descriptions.Item label="作废时间">
                            {formatDateTime(document.voided_at)}
                        </Descriptions.Item>
                        <Descriptions.Item label="来源单据">
                            {document.source_document
                                ? `${document.source_document.doc_no}（${document.source_document.id}）`
                                : '—'}
                        </Descriptions.Item>
                        <Descriptions.Item label="备注" span={3}>
                            {document.remark ?? '—'}
                        </Descriptions.Item>
                    </Descriptions>
                )}
            </Card>

            <Card title="明细行">
                <Table<DocumentLine>
                    rowKey="id"
                    size="small"
                    columns={lineColumns}
                    dataSource={document?.lines ?? []}
                    loading={loading}
                    pagination={false}
                    scroll={{ x: 'max-content' }}
                />
            </Card>

            {(document?.recommendation_decisions?.length ?? 0) > 0 && (
                <Card title="推荐与人工覆盖记录">
                    <Table
                        rowKey="id"
                        size="small"
                        pagination={false}
                        dataSource={document?.recommendation_decisions ?? []}
                        columns={[
                            { title: '类型', dataIndex: 'type', key: 'type', render: (value: string) => value === 'lot' ? '批次/库位' : '库位' },
                            { title: '原推荐', key: 'recommended', render: (_, row) => JSON.stringify(row.recommended) },
                            { title: '最终选择', key: 'selected', render: (_, row) => JSON.stringify(row.selected) },
                            { title: '覆盖原因', dataIndex: 'override_reason', key: 'override_reason', render: (value: string | null) => value ?? '未覆盖' },
                            { title: '操作人 ID', dataIndex: 'actor_id', key: 'actor_id' },
                            { title: '时间', dataIndex: 'created_at', key: 'created_at', render: formatDateTime },
                        ]}
                    />
                </Card>
            )}

            {document && document.generated_documents && document.generated_documents.length > 0 && (
                <Card title="生成的子单据">
                    <Table
                        rowKey="id"
                        size="small"
                        pagination={false}
                        dataSource={document.generated_documents}
                        columns={[
                            { title: '单号', dataIndex: 'doc_no', key: 'doc_no' },
                            { title: '类型', dataIndex: 'doc_type', key: 'doc_type' },
                            { title: '状态', dataIndex: 'status_label', key: 'status_label' },
                        ]}
                    />
                </Card>
            )}
        </div>
    );
}
