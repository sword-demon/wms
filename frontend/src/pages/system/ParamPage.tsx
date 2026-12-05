import { useCallback, useEffect, useState } from 'react';
import { App, Button, Card, InputNumber, Switch, Table, Tag, Typography } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { paramApi } from '../../api/endpoints';
import type { SystemParamRow } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';

/**
 * 系统参数：参数对所有登录用户可读，只有管理员能改。
 */
export function ParamPage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();

    const canManage = hasPermission(permission(PERMISSION_PREFIX.param, 'manage'));

    const [rows, setRows] = useState<SystemParamRow[]>([]);
    const [draft, setDraft] = useState<Record<string, number | boolean>>({});
    const [loading, setLoading] = useState(false);
    const [savingKey, setSavingKey] = useState<string | null>(null);

    const load = useCallback(async () => {
        setLoading(true);

        try {
            const result = await paramApi.list();

            setRows(result.params);
            setDraft(
                Object.fromEntries(result.params.map((param) => [param.key, param.value])),
            );
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '加载失败，请稍后重试');
        } finally {
            setLoading(false);
        }
    }, [message]);

    useEffect(() => {
        void load();
    }, [load]);

    const handleSave = async (param: SystemParamRow) => {
        const value = draft[param.key];

        if (value === undefined || value === param.value) {
            return;
        }

        setSavingKey(param.key);

        try {
            const result = await paramApi.update(param.key, value);

            setRows(result.params);
            setDraft(Object.fromEntries(result.params.map((item) => [item.key, item.value])));
            message.success('参数已保存');
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '保存失败');
        } finally {
            setSavingKey(null);
        }
    };

    const columns: TableProps<SystemParamRow>['columns'] = [
        {
            title: '参数',
            key: 'label',
            width: 220,
            render: (_, record) => (
                <span>
                    {record.label}
                    <Typography.Text type="secondary" className="!ml-2">
                        {record.key}
                    </Typography.Text>
                </span>
            ),
        },
        {
            title: '说明',
            dataIndex: 'description',
            key: 'description',
            width: 320,
        },
        {
            title: '类型',
            dataIndex: 'type',
            key: 'type',
            width: 90,
            render: (value: SystemParamRow['type']) => (
                <Tag color={value === 'bool' ? 'blue' : 'default'}>{value === 'bool' ? '开关' : '整数'}</Tag>
            ),
        },
        {
            title: '当前值',
            key: 'value',
            width: 220,
            render: (_, record) => {
                if (!canManage) {
                    return record.type === 'bool'
                        ? record.value
                            ? '开启'
                            : '关闭'
                        : String(record.value);
                }

                if (record.type === 'bool') {
                    return (
                        <Switch
                            checked={Boolean(draft[record.key])}
                            onChange={(checked) =>
                                setDraft((previous) => ({ ...previous, [record.key]: checked }))
                            }
                        />
                    );
                }

                return (
                    <InputNumber
                        style={{ width: 140 }}
                        min={record.min ?? undefined}
                        max={record.max ?? undefined}
                        value={draft[record.key] as number | undefined}
                        onChange={(value) =>
                            setDraft((previous) => ({
                                ...previous,
                                [record.key]: value === null ? record.value : Number(value),
                            }))
                        }
                    />
                );
            },
        },
        {
            title: '默认值',
            key: 'default',
            width: 100,
            render: (_, record) =>
                record.type === 'bool' ? (record.default ? '开启' : '关闭') : String(record.default),
        },
        {
            title: '取值范围',
            key: 'range',
            width: 140,
            render: (_, record) =>
                record.type === 'bool' ? '开启 / 关闭' : `${record.min ?? '-∞'} ~ ${record.max ?? '+∞'}`,
        },
        {
            title: '操作',
            key: 'action',
            width: 120,
            render: (_, record) => {
                if (!canManage) {
                    return '—';
                }

                const dirty = draft[record.key] !== undefined && draft[record.key] !== record.value;

                return (
                    <Button
                        type="link"
                        size="small"
                        disabled={!dirty}
                        loading={savingKey === record.key}
                        onClick={() => void handleSave(record)}
                    >
                        保存
                    </Button>
                );
            },
        },
    ];

    return (
        <div className="flex flex-col gap-4">
            <div>
                <Typography.Title level={4} className="!mb-1">
                    系统参数
                </Typography.Title>
                <Typography.Text type="secondary">
                    参数值对所有登录用户可读；只有拥有系统参数管理权限的用户可以修改。
                </Typography.Text>
            </div>

            <Card>
                <Table<SystemParamRow>
                    rowKey="key"
                    size="small"
                    columns={columns}
                    dataSource={rows}
                    loading={loading}
                    pagination={false}
                    scroll={{ x: 'max-content' }}
                />
            </Card>
        </div>
    );
}
