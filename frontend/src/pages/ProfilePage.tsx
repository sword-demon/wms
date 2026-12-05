import { useCallback, useEffect, useState } from 'react';
import {
    App,
    Button,
    Card,
    Form,
    Input,
    Popconfirm,
    Space,
    Table,
    Tag,
    Typography,
} from 'antd';
import type { TableProps } from 'antd';
import { ApiError } from '../api/client';
import { authApi, profileApi } from '../api/endpoints';
import type { AccessToken, UpdatePasswordPayload, UpdateProfilePayload } from '../api/types';
import { useAuth } from '../context/AuthContext';
import { applyApiFieldErrors } from '../lib/form';
import { formatDateTime } from '../lib/format';

export function ProfilePage() {
    const { user, updateUser } = useAuth();
    const { message } = App.useApp();
    const [profileForm] = Form.useForm<UpdateProfilePayload>();
    const [passwordForm] = Form.useForm<UpdatePasswordPayload>();
    const [savingProfile, setSavingProfile] = useState(false);
    const [savingPassword, setSavingPassword] = useState(false);
    const [devices, setDevices] = useState<AccessToken[]>([]);
    const [loadingDevices, setLoadingDevices] = useState(true);

    const loadDevices = useCallback(async () => {
        setLoadingDevices(true);
        try {
            const data = await authApi.tokens();
            setDevices(data.tokens);
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '获取登录设备失败');
        } finally {
            setLoadingDevices(false);
        }
    }, [message]);

    useEffect(() => {
        void loadDevices();
    }, [loadDevices]);

    useEffect(() => {
        if (user) {
            profileForm.setFieldsValue({ name: user.name, email: user.email });
        }
    }, [profileForm, user]);

    const handleProfileFinish = async (values: UpdateProfilePayload) => {
        setSavingProfile(true);
        try {
            const data = await profileApi.update(values);
            updateUser(data.user);
            message.success('个人资料已更新');
        } catch (error) {
            if (!applyApiFieldErrors(profileForm, error)) {
                message.error(error instanceof ApiError ? error.message : '保存失败');
            }
        } finally {
            setSavingProfile(false);
        }
    };

    const handlePasswordFinish = async (values: UpdatePasswordPayload) => {
        setSavingPassword(true);
        try {
            await profileApi.updatePassword(values);
            passwordForm.resetFields();
            message.success('密码已修改，其他设备已下线');
            await loadDevices();
        } catch (error) {
            if (!applyApiFieldErrors(passwordForm, error)) {
                message.error(error instanceof ApiError ? error.message : '修改失败');
            }
        } finally {
            setSavingPassword(false);
        }
    };

    const handleRevoke = async (id: number) => {
        try {
            await authApi.revokeToken(id);
            message.success('设备已下线');
            await loadDevices();
        } catch (error) {
            message.error(error instanceof ApiError ? error.message : '操作失败');
        }
    };

    const columns: TableProps<AccessToken>['columns'] = [
        {
            title: '设备',
            dataIndex: 'name',
            key: 'name',
            render: (name: string, record) => (
                <Space>
                    <span>{name}</span>
                    {record.is_current && <Tag color="blue">当前设备</Tag>}
                </Space>
            ),
        },
        {
            title: '令牌权限',
            dataIndex: 'abilities',
            key: 'abilities',
            responsive: ['md'],
            render: (abilities: string[]) => abilities.join('、'),
        },
        {
            title: '最近使用',
            dataIndex: 'last_used_at',
            key: 'last_used_at',
            render: (value: string | null) => formatDateTime(value),
        },
        {
            title: '过期时间',
            dataIndex: 'expires_at',
            key: 'expires_at',
            responsive: ['lg'],
            render: (value: string | null) => formatDateTime(value),
        },
        {
            title: '操作',
            key: 'action',
            render: (_, record) =>
                record.is_current ? (
                    <Typography.Text type="secondary">—</Typography.Text>
                ) : (
                    <Popconfirm
                        title="确认让该设备下线？"
                        okText="下线"
                        cancelText="取消"
                        onConfirm={() => handleRevoke(record.id)}
                    >
                        <Button type="link" danger size="small">
                            下线
                        </Button>
                    </Popconfirm>
                ),
        },
    ];

    return (
        <div className="flex flex-col gap-4">
            <Typography.Title level={4} className="!mb-0">
                个人中心
            </Typography.Title>

            <Card title="基本资料">
                <Form<UpdateProfilePayload>
                    form={profileForm}
                    layout="vertical"
                    onFinish={handleProfileFinish}
                    className="max-w-md"
                >
                    <Form.Item
                        name="name"
                        label="姓名"
                        rules={[{ required: true, message: '请输入姓名' }]}
                    >
                        <Input placeholder="请输入姓名" />
                    </Form.Item>

                    <Form.Item
                        name="email"
                        label="邮箱"
                        rules={[
                            { required: true, message: '请输入邮箱' },
                            { type: 'email', message: '邮箱格式不正确' },
                        ]}
                    >
                        <Input placeholder="请输入邮箱" />
                    </Form.Item>

                    <Button type="primary" htmlType="submit" loading={savingProfile}>
                        保存修改
                    </Button>
                </Form>
            </Card>

            <Card title="修改密码">
                <Form<UpdatePasswordPayload>
                    form={passwordForm}
                    layout="vertical"
                    onFinish={handlePasswordFinish}
                    className="max-w-md"
                >
                    <Form.Item
                        name="current_password"
                        label="当前密码"
                        rules={[{ required: true, message: '请输入当前密码' }]}
                    >
                        <Input.Password placeholder="请输入当前密码" autoComplete="current-password" />
                    </Form.Item>

                    <Form.Item
                        name="password"
                        label="新密码"
                        rules={[
                            { required: true, message: '请输入新密码' },
                            { min: 8, message: '新密码至少 8 位' },
                        ]}
                    >
                        <Input.Password placeholder="至少 8 位" autoComplete="new-password" />
                    </Form.Item>

                    <Form.Item
                        name="password_confirmation"
                        label="确认新密码"
                        dependencies={['password']}
                        rules={[
                            { required: true, message: '请再次输入新密码' },
                            ({ getFieldValue }) => ({
                                validator(_, value: string | undefined) {
                                    if (!value || getFieldValue('password') === value) {
                                        return Promise.resolve();
                                    }

                                    return Promise.reject(new Error('两次输入的新密码不一致'));
                                },
                            }),
                        ]}
                    >
                        <Input.Password placeholder="再次输入新密码" autoComplete="new-password" />
                    </Form.Item>

                    <Button type="primary" htmlType="submit" loading={savingPassword}>
                        修改密码
                    </Button>
                </Form>
            </Card>

            <Card title="登录设备">
                <Table<AccessToken>
                    rowKey="id"
                    size="small"
                    columns={columns}
                    dataSource={devices}
                    loading={loadingDevices}
                    pagination={false}
                    scroll={{ x: 'max-content' }}
                />
            </Card>
        </div>
    );
}
