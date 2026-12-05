import { useState } from 'react';
import { App, Alert, Button, Card, Form, Input, Typography } from 'antd';
import { LockOutlined, MailOutlined } from '@ant-design/icons';
import { useLocation, useNavigate } from 'react-router';
import { ApiError } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { applyApiFieldErrors } from '../lib/form';

interface LoginFormValues {
    email: string;
    password: string;
}

const APP_NAME = import.meta.env.VITE_APP_NAME || 'WMS 管理后台';

export function LoginPage() {
    const { login } = useAuth();
    const { message } = App.useApp();
    const navigate = useNavigate();
    const location = useLocation();
    const [form] = Form.useForm<LoginFormValues>();
    const [submitting, setSubmitting] = useState(false);

    const from = (location.state as { from?: string } | null)?.from ?? '/dashboard';

    const handleFinish = async (values: LoginFormValues) => {
        setSubmitting(true);

        try {
            await login(values.email, values.password);
            message.success('登录成功');
            navigate(from, { replace: true });
        } catch (error) {
            if (error instanceof ApiError) {
                message.error(error.message);
                applyApiFieldErrors(form, error);
            } else {
                message.error('登录失败，请稍后重试');
            }
        } finally {
            setSubmitting(false);
        }
    };

    const fillDemoAccount = () => {
        form.setFieldsValue({ email: 'admin@example.com', password: 'password' });
    };

    return (
        <div className="flex min-h-screen items-center justify-center bg-gradient-to-br from-slate-900 via-slate-800 to-blue-900 p-4">
            <Card className="w-full max-w-md shadow-2xl" variant="borderless">
                <div className="mb-6 text-center">
                    <div className="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-xl bg-blue-600 text-lg font-semibold text-white">
                        W
                    </div>
                    <Typography.Title level={3} className="!mb-1">
                        {APP_NAME}
                    </Typography.Title>
                    <Typography.Text type="secondary">使用邮箱与密码登录</Typography.Text>
                </div>

                <Form<LoginFormValues>
                    form={form}
                    layout="vertical"
                    size="large"
                    requiredMark={false}
                    onFinish={handleFinish}
                    autoComplete="on"
                >
                    <Form.Item
                        name="email"
                        label="邮箱"
                        rules={[
                            { required: true, message: '请输入邮箱' },
                            { type: 'email', message: '邮箱格式不正确' },
                        ]}
                    >
                        <Input
                            prefix={<MailOutlined />}
                            placeholder="admin@example.com"
                            autoComplete="username"
                        />
                    </Form.Item>

                    <Form.Item
                        name="password"
                        label="密码"
                        rules={[{ required: true, message: '请输入密码' }]}
                    >
                        <Input.Password
                            prefix={<LockOutlined />}
                            placeholder="请输入密码"
                            autoComplete="current-password"
                        />
                    </Form.Item>

                    <Form.Item className="!mb-2">
                        <Button type="primary" htmlType="submit" block loading={submitting}>
                            登录
                        </Button>
                    </Form.Item>
                </Form>

                <Alert
                    type="info"
                    showIcon
                    title="演示账号"
                    description={
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <span>admin@example.com / password</span>
                            <Button type="link" size="small" onClick={fillDemoAccount}>
                                填入
                            </Button>
                        </div>
                    }
                />
            </Card>
        </div>
    );
}
