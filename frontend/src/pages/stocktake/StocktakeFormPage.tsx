import { useEffect, useState } from 'react';
import { App, Button, Card, DatePicker, Form, Input, Result, Select, Space, Switch, Typography } from 'antd';
import { useNavigate } from 'react-router';
import dayjs from 'dayjs';
import { ApiError } from '../../api/client';
import { itemApi, paramApi, stocktakeApi, zoneApi } from '../../api/endpoints';
import type { StocktakePayload } from '../../api/endpoints';
import type { StocktakeScopeType } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { applyApiFieldErrors } from '../../lib/form';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { STOCKTAKE_SCOPE_OPTIONS } from '../../lib/stocktake';
import { useLocationOptions } from '../../hooks/useLocationOptions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';
import { useWarehouseOptions } from '../../hooks/useWarehouseOptions';
import type { LookupOption } from '../../hooks/useRemoteOptions';

interface FormValues {
    warehouse_id?: number;
    scope_type?: StocktakeScopeType;
    zone_ids?: number[];
    location_ids?: number[];
    item_ids?: number[];
    moved_from?: dayjs.Dayjs;
    moved_to?: dayjs.Dayjs;
    is_blind?: boolean;
    remark?: string;
}

/**
 * 新建盘点单：按范围抓取库存快照，范围创建后不可修改。
 */
export function StocktakeFormPage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const [form] = Form.useForm<FormValues>();
    const warehouseOptions = useWarehouseOptions();

    const warehouseId = Form.useWatch('warehouse_id', form);
    const scopeType = Form.useWatch('scope_type', form);

    const [zones, setZones] = useState<LookupOption[]>([]);
    const locationLookup = useLocationOptions(warehouseId ?? null);
    const itemLookup = useRemoteOptions(
        (params) => itemApi.list(params),
        (row) => ({ label: `${row.sku} ${row.name}`, value: row.id }),
    );

    const [saving, setSaving] = useState(false);

    // 盲盘默认值来自系统参数 stocktake_default_blind。
    useEffect(() => {
        let cancelled = false;

        paramApi
            .list()
            .then((result) => {
                if (cancelled) {
                    return;
                }

                const param = result.params.find((item) => item.key === 'stocktake_default_blind');

                form.setFieldValue('is_blind', typeof param?.value === 'boolean' ? param.value : false);
            })
            .catch(() => {
                // 参数读不到时按非盲盘处理，不阻塞开单。
            });

        return () => {
            cancelled = true;
        };
    }, [form]);

    // 库区按当前仓库加载；换仓库后清掉已选的库区与库位。
    useEffect(() => {
        form.setFieldsValue({ zone_ids: undefined, location_ids: undefined });

        if (!warehouseId) {
            setZones([]);
            return;
        }

        let cancelled = false;

        zoneApi
            .list({ warehouse_id: warehouseId, per_page: 200 })
            .then((result) => {
                if (!cancelled) {
                    setZones(
                        result.data.map((zone) => ({
                            label: `${zone.code} ${zone.name}`,
                            value: zone.id,
                        })),
                    );
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setZones([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [warehouseId, form]);

    // 换范围类型时清掉其它范围的选择，避免把上一个范围的 id 提交上去。
    useEffect(() => {
        form.setFieldsValue({
            zone_ids: undefined,
            location_ids: undefined,
            item_ids: undefined,
            moved_from: undefined,
            moved_to: undefined,
        });
    }, [scopeType, form]);

    const handleSubmit = async (values: FormValues) => {
        const payload: StocktakePayload = {
            warehouse_id: values.warehouse_id as number,
            scope_type: values.scope_type as StocktakeScopeType,
            is_blind: values.is_blind ?? false,
            remark: values.remark?.trim() ? values.remark.trim() : null,
        };

        if (payload.scope_type === 'zone') {
            payload.zone_ids = values.zone_ids ?? [];
        }

        if (payload.scope_type === 'location') {
            payload.location_ids = values.location_ids ?? [];
        }

        if (payload.scope_type === 'item') {
            payload.item_ids = values.item_ids ?? [];
        }

        if (payload.scope_type === 'moved') {
            payload.moved_from = values.moved_from?.format('YYYY-MM-DD HH:mm:ss');
            payload.moved_to = values.moved_to?.format('YYYY-MM-DD HH:mm:ss');
        }

        setSaving(true);

        try {
            const result = await stocktakeApi.create(payload);

            message.success('盘点单已创建，快照已生成');
            navigate(`/stocktake/${result.document.id}`);
        } catch (error) {
            if (!applyApiFieldErrors(form, error)) {
                message.error(error instanceof ApiError ? error.message : '创建失败');
            }
        } finally {
            setSaving(false);
        }
    };

    if (!hasPermission(permission(PERMISSION_PREFIX.stocktake, 'create'))) {
        return (
            <Result
                status="403"
                title="403"
                subTitle="没有新建盘点单的权限。"
                extra={
                    <Button type="primary" onClick={() => navigate('/stocktake')}>
                        返回盘点单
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
                        新建盘点单
                    </Typography.Title>
                </Space>
            </div>

            <Card title="盘点范围">
                <Form<FormValues>
                    form={form}
                    layout="vertical"
                    onFinish={(values) => void handleSubmit(values)}
                    className="!pt-2"
                >
                    <Form.Item
                        name="warehouse_id"
                        label="仓库"
                        rules={[{ required: true, message: '请选择仓库' }]}
                    >
                        <Select
                            placeholder="请选择仓库"
                            showSearch
                            optionFilterProp="label"
                            options={warehouseOptions}
                        />
                    </Form.Item>

                    <Form.Item
                        name="scope_type"
                        label="盘点范围"
                        rules={[{ required: true, message: '请选择盘点范围' }]}
                    >
                        <Select
                            placeholder="请选择盘点范围"
                            options={STOCKTAKE_SCOPE_OPTIONS.map((option) => ({
                                value: option.value,
                                label: option.label,
                            }))}
                        />
                    </Form.Item>

                    {scopeType === 'zone' && (
                        <Form.Item
                            name="zone_ids"
                            label="库区"
                            extra="快照取这些库区下所有库位的库存余额。"
                            rules={[{ required: true, message: '请选择至少一个库区' }]}
                        >
                            <Select
                                mode="multiple"
                                placeholder={warehouseId ? '请选择库区' : '请先选择仓库'}
                                options={zones}
                                disabled={zones.length === 0}
                                showSearch
                                optionFilterProp="label"
                            />
                        </Form.Item>
                    )}

                    {scopeType === 'location' && (
                        <Form.Item
                            name="location_ids"
                            label="库位"
                            extra="快照取这些库位的库存余额。"
                            rules={[{ required: true, message: '请选择至少一个库位' }]}
                        >
                            <Select
                                mode="multiple"
                                placeholder="请选择库位"
                                loading={locationLookup.loading}
                                options={locationLookup.options}
                                showSearch
                                optionFilterProp="label"
                                onSearch={locationLookup.search}
                                filterOption={false}
                            />
                        </Form.Item>
                    )}

                    {scopeType === 'item' && (
                        <Form.Item
                            name="item_ids"
                            label="商品"
                            extra="快照取这些商品在该仓库所有库位的库存余额。"
                            rules={[{ required: true, message: '请选择至少一个商品' }]}
                        >
                            <Select
                                mode="multiple"
                                placeholder="请选择商品"
                                loading={itemLookup.loading}
                                options={itemLookup.options}
                                showSearch
                                filterOption={false}
                                onSearch={itemLookup.search}
                            />
                        </Form.Item>
                    )}

                    {scopeType === 'moved' && (
                        <>
                            <Form.Item
                                name="moved_from"
                                label="动碰起始时间"
                                rules={[{ required: true, message: '请选择起始时间' }]}
                            >
                                <DatePicker
                                    showTime
                                    format="YYYY-MM-DD HH:mm:ss"
                                    style={{ width: 220 }}
                                />
                            </Form.Item>

                            <Form.Item
                                name="moved_to"
                                label="动碰结束时间"
                                rules={[{ required: true, message: '请选择结束时间' }]}
                            >
                                <DatePicker
                                    showTime
                                    format="YYYY-MM-DD HH:mm:ss"
                                    style={{ width: 220 }}
                                />
                            </Form.Item>
                        </>
                    )}

                    <Form.Item
                        name="is_blind"
                        label="盲盘"
                        valuePropName="checked"
                        extra="盲盘时录入页不显示快照数量，避免录入人员看到系统数量。"
                    >
                        <Switch />
                    </Form.Item>

                    <Form.Item name="remark" label="备注">
                        <Input.TextArea rows={3} maxLength={500} placeholder="盘点说明（选填）" />
                    </Form.Item>

                    <Form.Item>
                        <Space>
                            <Button type="primary" htmlType="submit" loading={saving}>
                                创建
                            </Button>
                            <Button onClick={() => navigate('/stocktake')}>取消</Button>
                        </Space>
                    </Form.Item>
                </Form>
            </Card>
        </div>
    );
}
