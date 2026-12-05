import { useEffect, useState } from 'react';
import { App, Button, Form, Input, Modal, Tag } from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../../api/client';
import { CrudPage } from '../../components/CrudPage';
import { roleApi, userApi, warehouseApi } from '../../api/endpoints';
import type { UserPayload } from '../../api/endpoints';
import type { Role, User } from '../../api/types';
import { useAuth } from '../../context/AuthContext';
import { formatDateTime } from '../../lib/format';
import { PERMISSION_PREFIX, permission } from '../../lib/permissions';
import { useRemoteOptions } from '../../hooks/useRemoteOptions';

export function UserPage() {
    const { hasPermission } = useAuth();
    const { message } = App.useApp();
    const [resetTarget, setResetTarget] = useState<User | null>(null);
    const [resetForm] = Form.useForm<{ password: string }>();
    const [resetting, setResetting] = useState(false);
    const [roles, setRoles] = useState<Role[]>([]);

    const warehouseLookup = useRemoteOptions(
        (params) => warehouseApi.list(params),
        (row) => ({ label: `${row.code} ${row.name}`, value: row.id }),
    );

    useEffect(() => {
        let cancelled = false;

        roleApi
            .list({ per_page: 100 })
            .then((result) => {
                if (!cancelled) {
                    setRoles(result.data);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setRoles([]);
                }
            });

        return () => {
            cancelled = true;
        };
    }, []);

    const roleOptions = roles.map((role) => ({ label: role.name, value: role.id }));

    const columns: TableProps<User>['columns'] = [
        { title: '姓名', dataIndex: 'name', key: 'name', width: 140 },
        { title: '邮箱', dataIndex: 'email', key: 'email', width: 220 },
        {
            title: '角色',
            key: 'role',
            width: 160,
            render: (_, record) => record.role?.name ?? '—',
        },
        {
            title: '授权仓库',
            key: 'warehouses',
            width: 240,
            render: (_, record) =>
                record.warehouses && record.warehouses.length > 0
                    ? record.warehouses.map((warehouse) => warehouse.name).join('、')
                    : record.role?.is_super
                      ? '全部仓库'
                      : '—',
        },
        {
            title: '状态',
            dataIndex: 'is_active',
            key: 'is_active',
            width: 100,
            render: (value: boolean) =>
                value ? <Tag color="success">启用</Tag> : <Tag color="error">停用</Tag>,
        },
        {
            title: '创建时间',
            dataIndex: 'created_at',
            key: 'created_at',
            width: 180,
            render: (value: string | null) => formatDateTime(value),
        },
    ];

    const handleResetPassword = async (values: { password: string }) => {
        if (!resetTarget) {
            return;
        }

        setResetting(true);

        try {
            await userApi.resetPassword(resetTarget.id, values.password);
            message.success('密码已重置，该用户的令牌已全部撤销');
            setResetTarget(null);
            resetForm.resetFields();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '重置失败');
        } finally {
            setResetting(false);
        }
    };

    return (
        <>
            <CrudPage<User, UserPayload>
                title="用户管理"
                permissionCodes={{
                    view: permission(PERMISSION_PREFIX.user, 'view'),
                    create: permission(PERMISSION_PREFIX.user, 'create'),
                    update: permission(PERMISSION_PREFIX.user, 'update'),
                    disable: permission(PERMISSION_PREFIX.user, 'disable'),
                }}
                list={userApi.list}
                create={userApi.create}
                update={userApi.update}
                disable={userApi.disable}
                filters={[
                    { name: 'q', label: '关键字', type: 'text', placeholder: '姓名或邮箱' },
                    { name: 'role_id', label: '角色', type: 'select', options: roleOptions },
                    {
                        name: 'is_active',
                        label: '状态',
                        type: 'select',
                        options: [
                            { label: '启用', value: 1 },
                            { label: '停用', value: 0 },
                        ],
                    },
                ]}
                formFields={(_values, context) => [
                    { name: 'name', label: '姓名', type: 'text', required: true, maxLength: 100 },
                    {
                        name: 'email',
                        label: '邮箱',
                        type: 'text',
                        required: true,
                        maxLength: 150,
                        placeholder: 'someone@example.com',
                    },
                    ...(context.editing
                        ? []
                        : [
                              {
                                  name: 'password',
                                  label: '初始密码',
                                  type: 'text' as const,
                                  required: true,
                                  extra: '至少 8 位，用户可在个人中心修改。',
                              },
                          ]),
                    {
                        name: 'role_id',
                        label: '角色',
                        type: 'select',
                        required: true,
                        options: roleOptions,
                    },
                    {
                        name: 'warehouse_ids',
                        label: '授权仓库',
                        type: 'multiselect',
                        options: warehouseLookup.options,
                        extra: '不选表示不授权任何仓库；超级管理员角色不受仓库限制。',
                    },
                ]}
                initialValues={{ warehouse_ids: [] }}
                toFormValues={(record) => ({
                    name: record.name,
                    email: record.email,
                    role_id: record.role?.id,
                    warehouse_ids: record.warehouses?.map((warehouse) => warehouse.id) ?? [],
                })}
                columns={columns}
                canDisable={(record) => record.is_active}
                disableConfirmText="确认停用该用户？停用后该用户的全部令牌会被撤销。"
                rowActions={(record) =>
                    hasPermission(permission(PERMISSION_PREFIX.user, 'reset-password')) ? (
                        <Button
                            type="link"
                            size="small"
                            onClick={() => {
                                setResetTarget(record);
                                resetForm.resetFields();
                            }}
                        >
                            重置密码
                        </Button>
                    ) : null
                }
            />

            <Modal
                open={resetTarget !== null}
                title={`重置密码：${resetTarget?.name ?? ''}`}
                onCancel={() => setResetTarget(null)}
                onOk={() => resetForm.submit()}
                confirmLoading={resetting}
                forceRender
            >
                <Form<{ password: string }>
                    form={resetForm}
                    layout="vertical"
                    onFinish={handleResetPassword}
                    className="!pt-2"
                >
                    <Form.Item
                        name="password"
                        label="新密码"
                        rules={[
                            { required: true, message: '请输入新密码' },
                            { min: 8, message: '密码至少 8 位' },
                        ]}
                    >
                        <Input.Password placeholder="至少 8 位" autoComplete="new-password" />
                    </Form.Item>
                </Form>
            </Modal>
        </>
    );
}
