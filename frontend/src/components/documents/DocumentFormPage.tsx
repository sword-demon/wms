import { useCallback, useEffect, useRef, useState } from 'react';
import {
    App,
    Button,
    Card,
    DatePicker,
    Form,
    Input,
    InputNumber,
    Select,
    Space,
    Typography,
} from 'antd';
import dayjs from 'dayjs';
import type { Dayjs } from 'dayjs';
import { useNavigate } from 'react-router';
import { ApiError } from '../../api/client';
import { documentApi, itemApi, locationApi, partnerApi, stockApi, transferApi } from '../../api/endpoints';
import type { DocumentLinePayload } from '../../api/endpoints';
import type { OutboundSuggestionRow } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { collectRowErrors } from '../../lib/errors';
import type { DocumentTypeConfig } from '../../lib/documents';
import { permission } from '../../lib/permissions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';
import { useLocationOptions } from '../../hooks/useLocationOptions';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';

export interface DocumentFormPageProps {
    config: DocumentTypeConfig;
    /** 传入则进入编辑模式。 */
    documentId?: number;
}

interface HeaderValues {
    warehouse_id?: number;
    target_warehouse_id?: number;
    biz_type?: string;
    partner_id?: number;
    remark?: string;
}

interface LineForm {
    key: string;
    item_id?: number;
    lot_no?: string;
    production_date?: Dayjs | null;
    expiry_date?: Dayjs | null;
    location_id?: number;
    stock_key?: string;
    to_location_id?: number;
    quantity?: string;
    remark?: string;
    recommendationDecision?: {
        id?: number;
        type: 'location' | 'lot';
        recommended: Record<string, number | string | null>;
        selected: Record<string, number | string | null>;
        override_reason?: string;
    };
    recommendationReason?: string;
    recommendationDecisionDirty?: boolean;
}

/**
 * 单据新建 / 编辑页（入库 / 出库 / 移库 / 调拨共用）。
 */
export function DocumentFormPage({ config, documentId }: DocumentFormPageProps) {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const [form] = Form.useForm<HeaderValues>();

    const [lines, setLines] = useState<LineForm[]>([]);
    const [saving, setSaving] = useState(false);
    const [loading, setLoading] = useState(documentId !== undefined);
    const [lineErrors, setLineErrors] = useState<Record<string, string>>({});
    const keySeed = useRef(0);

    const warehouseId = Form.useWatch('warehouse_id', form);
    const targetWarehouseId = Form.useWatch('target_warehouse_id', form);

    const warehouseOptions = useWarehouseOptions();

    const partnerLookup = useRemoteOptions(
        (params) => partnerApi.list(params),
        (row) => ({ label: `${row.code} ${row.name}`, value: row.id }),
    );

    const itemLookup = useRemoteOptions(
        (params) => itemApi.list(params),
        (row) => ({ label: `${row.sku} ${row.name}`, value: row.id }),
    );

    const sourceLocations = useLocationOptions(warehouseId);
    const targetLocations = useLocationOptions(
        config.needTargetWarehouse ? targetWarehouseId : warehouseId,
    );

    const createLine = useCallback((): LineForm => {
        keySeed.current += 1;

        return { key: `line-${keySeed.current}` };
    }, []);

    useEffect(() => {
        if (documentId === undefined) {
            setLines([createLine()]);
            return;
        }

        let cancelled = false;

        documentApi
            .show(documentId)
            .then((result) => {
                if (cancelled) {
                    return;
                }

                const document = result.document;
                form.setFieldsValue({
                    warehouse_id: document.warehouse_id,
                    target_warehouse_id: document.target_warehouse_id ?? undefined,
                    biz_type: document.biz_type ?? undefined,
                    partner_id: document.partner_id ?? undefined,
                    remark: document.remark ?? undefined,
                });

                setLines(
                    (document.lines ?? []).map((line) => ({
                        ...(() => {
                            const latestDecision = (document.recommendation_decisions ?? [])
                                .filter((decision) => decision.document_line_id === line.id)
                                .at(-1);

                            return {
                                recommendationDecision: latestDecision ? {
                                    id: latestDecision.id,
                                    type: latestDecision.type,
                                    recommended: latestDecision.recommended,
                                    selected: { ...latestDecision.selected },
                                    override_reason: latestDecision.override_reason ?? undefined,
                                } : undefined,
                                recommendationReason: latestDecision?.override_reason ?? undefined,
                                recommendationDecisionDirty: false,
                            };
                        })(),
                        key: `line-${line.id}`,
                        item_id: line.item_id,
                        lot_no: line.lot?.lot_no,
                        production_date: line.lot?.production_date
                            ? dayjs(line.lot.production_date)
                            : null,
                        expiry_date: line.lot?.expiry_date ? dayjs(line.lot.expiry_date) : null,
                        location_id: line.location_id,
                        stock_key:
                            line.lot_id && line.location_id
                                ? `${line.lot_id}:${line.location_id}`
                                : undefined,
                        to_location_id: line.to_location_id ?? undefined,
                        quantity: String(line.quantity),
                        remark: line.remark ?? undefined,
                    })),
                );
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
    }, [createLine, documentId, form, message]);

    const updateLine = (key: string, patch: Partial<LineForm>) => {
        setLines((previous) =>
            previous.map((line) => (line.key === key ? { ...line, ...patch } : line)),
        );
    };

    const removeLine = (key: string) => {
        setLines((previous) => previous.filter((line) => line.key !== key));
        setLineErrors((previous) => {
            const next = { ...previous };
            delete next[key];
            return next;
        });
    };

    const validateLines = (): boolean => {
        const errors: Record<string, string> = {};

        if (lines.length === 0) {
            message.warning('至少需要一行明细');
            return false;
        }

        for (const line of lines) {
            if (!line.item_id) {
                errors[line.key] = '请选择商品';
                continue;
            }

            if (!line.quantity || Number(line.quantity) <= 0) {
                errors[line.key] = '数量必须大于 0';
                continue;
            }

            const recommendation = line.recommendationDecision?.recommended;
            const selected = line.recommendationDecision?.selected;
            const hasRecommendationOverride = recommendation !== undefined && selected !== undefined
                && (recommendation.lot_id !== selected.lot_id
                    || recommendation.location_id !== selected.location_id
                    || String(recommendation.quantity ?? '') !== String(selected.quantity ?? ''));

            if (hasRecommendationOverride && !line.recommendationReason?.trim()) {
                errors[line.key] = '覆盖推荐结果时请填写原因';
                continue;
            }

            if (config.lotMode === 'input') {
                if (!line.lot_no) {
                    errors[line.key] = '请填写批号';
                    continue;
                }

                if (!line.location_id) {
                    errors[line.key] = '请选择库位';
                    continue;
                }
            } else {
                if (!line.stock_key) {
                    errors[line.key] = '请选择批次与库位';
                    continue;
                }

                if (
                    (config.docType === 'move' || config.docType === 'transfer') &&
                    !line.to_location_id
                ) {
                    errors[line.key] = '请选择目标库位';
                    continue;
                }
            }
        }

        setLineErrors(errors);

        return Object.keys(errors).length === 0;
    };

    const buildLines = (): DocumentLinePayload[] =>
        lines.map((line) => {
            const base = {
                item_id: line.item_id as number,
                quantity: line.quantity as string,
                remark: line.remark ?? null,
            };

            if (config.lotMode === 'input') {
                return {
                    ...base,
                    lot_no: line.lot_no ?? null,
                    production_date: line.production_date
                        ? line.production_date.format('YYYY-MM-DD')
                        : null,
                    expiry_date: line.expiry_date ? line.expiry_date.format('YYYY-MM-DD') : null,
                    location_id: line.location_id as number,
                    ...(line.recommendationDecision && line.recommendationDecisionDirty ? {
                        recommendation_decision: {
                            ...line.recommendationDecision,
                            selected: { location_id: line.location_id as number } as Record<string, number | string | null>,
                            override_reason: line.recommendationReason,
                        },
                    } : {}),
                };
            }

            const [lotId, locationId] = (line.stock_key ?? '').split(':').map((part) => Number(part));

            return {
                ...base,
                lot_id: lotId,
                location_id: locationId,
                to_location_id: line.to_location_id ?? null,
                ...(line.recommendationDecision && line.recommendationDecisionDirty ? {
                    recommendation_decision: {
                        ...line.recommendationDecision,
                        selected: {
                            lot_id: lotId,
                            location_id: locationId,
                            quantity: line.quantity as string,
                        } as Record<string, number | string | null>,
                        override_reason: line.recommendationReason,
                    },
                } : {}),
            };
        });

    const handleSubmit = async () => {
        let header: HeaderValues;

        try {
            header = await form.validateFields();
        } catch {
            return;
        }

        if (!validateLines()) {
            return;
        }

        const payloadLines = buildLines();

        setSaving(true);
        setLineErrors({});

        try {
            if (config.useTransferApi) {
                if (documentId === undefined) {
                    await transferApi.create({
                        warehouse_id: header.warehouse_id as number,
                        target_warehouse_id: header.target_warehouse_id as number,
                        remark: header.remark ?? null,
                        lines: payloadLines,
                    });
                }
            } else if (documentId === undefined) {
                await documentApi.create({
                    doc_type: config.docType,
                    biz_type: header.biz_type ?? null,
                    warehouse_id: header.warehouse_id as number,
                    partner_id: header.partner_id ?? null,
                    remark: header.remark ?? null,
                    lines: payloadLines,
                });
            } else {
                await documentApi.update(documentId, {
                    doc_type: config.docType,
                    biz_type: header.biz_type ?? null,
                    warehouse_id: header.warehouse_id as number,
                    partner_id: header.partner_id ?? null,
                    remark: header.remark ?? null,
                    lines: payloadLines,
                });
            }

            message.success(`${config.title}已保存`);
            navigate(config.basePath);
        } catch (error) {
            if (error instanceof ApiError) {
                const nested = collectRowErrors(error.errors, 'lines');

                if (nested.length > 0) {
                    const errors: Record<string, string> = {};

                    nested.forEach((item) => {
                        const line = lines[item.row - 1];

                        if (line) {
                            errors[line.key] = `${item.field}：${item.message}`;
                        }
                    });

                    setLineErrors(errors);
                }

                message.error(error.message);
            } else {
                message.error('保存失败，请稍后重试');
            }
        } finally {
            setSaving(false);
        }
    };

    const canSubmit = hasPermission(
        permission(config.permissionPrefix, documentId === undefined ? 'create' : 'update'),
    );

    const title = `${documentId === undefined ? '新建' : '编辑'}${config.title}`;

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Typography.Title level={4} className="!mb-0">
                    {title}
                </Typography.Title>
                <Space>
                    <Button onClick={() => navigate(config.basePath)}>取消</Button>
                    <Button
                        type="primary"
                        loading={saving}
                        disabled={!canSubmit}
                        onClick={() => void handleSubmit()}
                    >
                        保存
                    </Button>
                </Space>
            </div>

            <Card title="单据信息" loading={loading}>
                <Form<HeaderValues> form={form} layout="vertical">
                    <div className="grid gap-x-4 md:grid-cols-2">
                        <Form.Item
                            name="warehouse_id"
                            label="仓库"
                            rules={[{ required: true, message: '请选择仓库' }]}
                        >
                            <Select
                                showSearch
                                optionFilterProp="label"
                                placeholder="请选择仓库"
                                options={warehouseOptions}
                            />
                        </Form.Item>

                        {config.needTargetWarehouse && (
                            <Form.Item
                                name="target_warehouse_id"
                                label="目标仓库"
                                rules={[{ required: true, message: '请选择目标仓库' }]}
                            >
                                <Select
                                    showSearch
                                    optionFilterProp="label"
                                    placeholder="请选择目标仓库"
                                    options={warehouseOptions}
                                />
                            </Form.Item>
                        )}

                        {config.bizTypes.length > 0 && (
                            <Form.Item
                                name="biz_type"
                                label="业务类型"
                                rules={[{ required: true, message: '请选择业务类型' }]}
                            >
                                <Select
                                    placeholder="请选择业务类型"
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
                                    allowClear
                                    showSearch
                                    filterOption={false}
                                    onSearch={partnerLookup.search}
                                    loading={partnerLookup.loading}
                                    placeholder="可选"
                                    options={partnerLookup.options}
                                />
                            </Form.Item>
                        )}
                    </div>

                    <Form.Item name="remark" label="备注">
                        <Input.TextArea rows={2} maxLength={500} placeholder="选填" />
                    </Form.Item>
                </Form>
            </Card>

            <Card
                title="明细行"
                extra={
                    <Button
                        type="dashed"
                        onClick={() => setLines((previous) => [...previous, createLine()])}
                    >
                        添加明细行
                    </Button>
                }
            >
                <div className="flex flex-col gap-3">
                    {lines.length === 0 && (
                        <Typography.Text type="secondary">
                            还没有明细行，请点击「添加明细行」。
                        </Typography.Text>
                    )}

                    {lines.map((line, index) => (
                        <div key={line.key} className="rounded-lg border border-gray-200 bg-white p-3">
                            <div className="mb-2 flex items-center justify-between">
                                <Typography.Text strong>第 {index + 1} 行</Typography.Text>
                                <Button type="link" size="small" danger onClick={() => removeLine(line.key)}>
                                    删除
                                </Button>
                            </div>

                            <div className="grid gap-x-4 md:grid-cols-3">
                                <Form.Item
                                    label="商品"
                                    required
                                    validateStatus={lineErrors[line.key] ? 'error' : undefined}
                                    help={lineErrors[line.key]}
                                >
                                    <Select
                                        showSearch
                                        filterOption={false}
                                        onSearch={itemLookup.search}
                                        loading={itemLookup.loading}
                                        placeholder="请选择商品"
                                        options={itemLookup.options}
                                        value={line.item_id}
                                        onChange={(value) => updateLine(line.key, { item_id: value })}
                                    />
                                </Form.Item>

                                {config.lotMode === 'input' ? (
                                    <>
                                        <Form.Item label="批号" required>
                                            <Input
                                                placeholder="请输入批号"
                                                maxLength={50}
                                                value={line.lot_no}
                                                onChange={(event) =>
                                                    updateLine(line.key, { lot_no: event.target.value })
                                                }
                                            />
                                        </Form.Item>
                                        <Form.Item label="库位" required>
                                            <Select
                                                showSearch
                                                optionFilterProp="label"
                                                placeholder="请选择库位"
                                                options={sourceLocations.options}
                                                onSearch={sourceLocations.search}
                                                loading={sourceLocations.loading}
                                                value={line.location_id}
                                                onChange={(value) =>
                                                    updateLine(line.key, {
                                                        location_id: value,
                                                        ...(line.recommendationDecision ? {
                                                            recommendationDecision: {
                                                                ...line.recommendationDecision,
                                                                selected: { location_id: value },
                                                            },
                                                            recommendationDecisionDirty: true,
                                                        } : {}),
                                                    })
                                                }
                                            />
                                        </Form.Item>
                                        {config.docType === 'inbound' && warehouseId && line.item_id && (
                                            <Button size="small" onClick={async () => {
                                                try {
                                                    const result = await locationApi.recommendations({
                                                        warehouse_id: warehouseId,
                                                        mode: 'inbound',
                                                    });
                                                    const recommendation = result.rows[0];
                                                    if (recommendation) {
                                                        updateLine(line.key, {
                                                            location_id: recommendation.location_id,
                                                            recommendationDecision: {
                                                                type: 'location',
                                                                recommended: { location_id: recommendation.location_id },
                                                                selected: { location_id: recommendation.location_id },
                                                            },
                                                            recommendationDecisionDirty: true,
                                                        });
                                                        message.success(`已推荐库位 ${recommendation.location_code}`);
                                                    } else {
                                                        message.warning('当前没有符合条件的启用库位');
                                                    }
                                                } catch (error) {
                                                    message.error(error instanceof ApiError ? error.message : '获取库位建议失败');
                                                }
                                            }}>推荐上架库位</Button>
                                        )}
                                        {line.recommendationDecision?.type === 'location'
                                            && line.recommendationDecision.recommended.location_id !== line.recommendationDecision.selected.location_id
                                            && <Input placeholder="请说明覆盖库位推荐的原因" value={line.recommendationReason}
                                                onChange={(event) => updateLine(line.key, { recommendationReason: event.target.value })} />}
                                        <Form.Item label="生产日期">
                                            <DatePicker
                                                style={{ width: '100%' }}
                                                value={line.production_date}
                                                onChange={(value) =>
                                                    updateLine(line.key, { production_date: value })
                                                }
                                            />
                                        </Form.Item>
                                        <Form.Item label="有效期">
                                            <DatePicker
                                                style={{ width: '100%' }}
                                                value={line.expiry_date}
                                                onChange={(value) =>
                                                    updateLine(line.key, { expiry_date: value })
                                                }
                                            />
                                        </Form.Item>
                                    </>
                                ) : (
                                    <>
                                        <Form.Item
                                            label="批次与库位"
                                            required
                                            extra={
                                                config.docType === 'outbound' ? (
                                                    <SuggestionButton
                                                        warehouseId={warehouseId}
                                                        itemId={line.item_id}
                                                        onApply={(row) =>
                                                            updateLine(line.key, {
                                                                stock_key: `${row.lot_id}:${row.location_id}`,
                                                                quantity: row.suggested_quantity,
                                                                recommendationDecision: {
                                                                    type: 'lot',
                                                                    recommended: {
                                                                        lot_id: row.lot_id,
                                                                        location_id: row.location_id,
                                                                        quantity: row.suggested_quantity,
                                                                    },
                                                                    selected: {
                                                                        lot_id: row.lot_id,
                                                                        location_id: row.location_id,
                                                                        quantity: row.suggested_quantity,
                                                                    },
                                                                },
                                                                recommendationDecisionDirty: true,
                                                            })
                                                        }
                                                    />
                                                ) : undefined
                                            }
                                        >
                                            <StockLotSelect
                                                warehouseId={warehouseId}
                                                itemId={line.item_id}
                                                value={line.stock_key}
                                                onChange={(value) =>
                                                    updateLine(line.key, {
                                                        stock_key: value,
                                                        ...(line.recommendationDecision ? {
                                                            recommendationDecision: {
                                                                ...line.recommendationDecision,
                                                                selected: {
                                                                    lot_id: Number(value.split(':')[0]),
                                                                    location_id: Number(value.split(':')[1]),
                                                                    quantity: line.quantity ?? null,
                                                                },
                                                            },
                                                            recommendationDecisionDirty: true,
                                                        } : {}),
                                                    })
                                                }
                                            />
                                        </Form.Item>
                                        {line.recommendationDecision?.type === 'lot'
                                            && (line.recommendationDecision.recommended.lot_id !== line.recommendationDecision.selected.lot_id
                                                || line.recommendationDecision.recommended.location_id !== line.recommendationDecision.selected.location_id)
                                            && <Input placeholder="请说明覆盖批次/库位推荐的原因" value={line.recommendationReason}
                                                onChange={(event) => updateLine(line.key, { recommendationReason: event.target.value })} />}

                                        {(config.docType === 'move' || config.docType === 'transfer') && (
                                            <Form.Item label="目标库位" required>
                                                <Select
                                                    showSearch
                                                    optionFilterProp="label"
                                                    placeholder="请选择目标库位"
                                                    options={targetLocations.options}
                                                    onSearch={targetLocations.search}
                                                    loading={targetLocations.loading}
                                                    value={line.to_location_id}
                                                    onChange={(value) =>
                                                        updateLine(line.key, { to_location_id: value })
                                                    }
                                                />
                                            </Form.Item>
                                        )}
                                    </>
                                )}

                                <Form.Item label="数量" required>
                                    <InputNumber
                                        stringMode
                                        style={{ width: '100%' }}
                                        placeholder="请输入数量"
                                        value={line.quantity}
                                        onChange={(value) =>
                                            updateLine(line.key, {
                                                quantity: value ?? undefined,
                                                ...(line.recommendationDecision ? {
                                                    recommendationDecision: {
                                                        ...line.recommendationDecision,
                                                        selected: {
                                                            ...line.recommendationDecision.selected,
                                                            quantity: value ?? null,
                                                        },
                                                    },
                                                    recommendationDecisionDirty: true,
                                                } : {}),
                                            })
                                        }
                                    />
                                </Form.Item>

                                <Form.Item label="备注">
                                    <Input
                                        maxLength={255}
                                        placeholder="选填"
                                        value={line.remark}
                                        onChange={(event) =>
                                            updateLine(line.key, { remark: event.target.value })
                                        }
                                    />
                                </Form.Item>
                            </div>
                        </div>
                    ))}
                </div>
            </Card>
        </div>
    );
}

interface StockLotSelectProps {
    warehouseId?: number;
    itemId?: number;
    value?: string;
    onChange?: (value: string) => void;
}

interface SuggestionButtonProps {
    warehouseId?: number;
    itemId?: number;
    onApply: (row: OutboundSuggestionRow) => void;
}

/**
 * 出库建议：按「近效期优先 → 入库时间优先」给出批次与建议数量。
 */
function SuggestionButton({ warehouseId, itemId, onApply }: SuggestionButtonProps) {
    const { message } = App.useApp();
    const [loading, setLoading] = useState(false);

    if (!warehouseId || !itemId) {
        return null;
    }

    return (
        <Button
            size="small"
            type="link"
            loading={loading}
            onClick={async () => {
                setLoading(true);

                try {
                    const result = await stockApi.outboundSuggestions({
                        warehouse_id: warehouseId,
                        item_id: itemId,
                    });

                    const row = result.rows[0];

                    if (!row) {
                        message.warning('该商品在所选仓库没有可用库存');
                        return;
                    }

                    onApply(row);
                    message.info(result.explanation);
                    message.info('排序依据：近效期优先，其次按入库时间；停用库位及无可用量候选已过滤');

                    if (result.shortage && Number(result.shortage) > 0) {
                        message.warning(`库存不足，还差 ${result.shortage}`);
                    } else {
                        message.success('已按出库建议填充批次与数量');
                    }
                } catch (error) {
                    message.error(error instanceof ApiError ? error.message : '获取出库建议失败');
                } finally {
                    setLoading(false);
                }
            }}
        >
            按出库建议填充
        </Button>
    );
}

/**
 * 选择已有批次与来源库位：数据来自库存余额接口。
 */
function StockLotSelect({ warehouseId, itemId, value, onChange }: StockLotSelectProps) {
    const [options, setOptions] = useState<{ label: string; value: string }[]>([]);
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        if (!warehouseId || !itemId) {
            setOptions([]);
            return;
        }

        let cancelled = false;

        setLoading(true);

        stockApi
            .balances({ warehouse_id: warehouseId, item_id: itemId, hide_zero: 0 })
            .then((result) => {
                if (cancelled) {
                    return;
                }

                setOptions(
                    result.data.map((balance) => ({
                        label: `批号 ${balance.lot?.lot_no ?? '—'} / 库位 ${balance.location?.code ?? '—'} / 可用 ${balance.quantity}`,
                        value: `${balance.lot_id}:${balance.location_id}`,
                    })),
                );
            })
            .catch(() => {
                if (!cancelled) {
                    setOptions([]);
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
    }, [warehouseId, itemId]);

    return (
        <Select
            showSearch
            optionFilterProp="label"
            placeholder={itemId ? '请选择批次与库位' : '请先选择商品'}
            disabled={!itemId}
            loading={loading}
            options={options}
            value={value}
            onChange={onChange}
        />
    );
}
