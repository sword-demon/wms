import { useEffect, useState } from 'react';
import { Alert, Card, Col, Descriptions, Row, Skeleton, Statistic, Typography } from 'antd';
import { ApiError } from '../api/client';
import { dashboardApi } from '../api/endpoints';
import type { DashboardSummary } from '../api/types';
import { useAuth } from '../context/AuthContext';
import { formatDateTime } from '../lib/format';

export function DashboardPage() {
    const { user, token } = useAuth();
    const [summary, setSummary] = useState<DashboardSummary | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        let cancelled = false;

        const load = async () => {
            try {
                const data = await dashboardApi.summary();
                if (!cancelled) {
                    setSummary(data);
                    setError(null);
                }
            } catch (e) {
                if (!cancelled) {
                    setError(e instanceof ApiError ? e.message : '加载失败，请稍后重试');
                }
            } finally {
                if (!cancelled) {
                    setLoading(false);
                }
            }
        };

        void load();

        return () => {
            cancelled = true;
        };
    }, []);

    return (
        <div className="flex flex-col gap-4">
            <div>
                <Typography.Title level={4} className="!mb-1">
                    你好，{user?.name}
                </Typography.Title>
                <Typography.Text type="secondary">
                    当前数据来自受保护接口 /api/v1/dashboard/summary
                </Typography.Text>
            </div>

            {error && <Alert type="error" showIcon title={error} />}

            <Row gutter={[16, 16]}>
                {loading
                    ? [0, 1, 2].map((index) => (
                          <Col key={index} xs={24} sm={12} lg={8}>
                              <Card>
                                  <Skeleton active paragraph={false} />
                              </Card>
                          </Col>
                      ))
                    : summary?.stats.map((stat) => (
                          <Col key={stat.key} xs={24} sm={12} lg={8}>
                              <Card>
                                  <Statistic title={stat.label} value={stat.value} />
                              </Card>
                          </Col>
                      ))}
            </Row>

            <Card title="当前会话">
                <Descriptions column={{ xs: 1, sm: 2 }} size="small" bordered>
                    <Descriptions.Item label="登录设备">
                        {token?.name ?? '—'}
                    </Descriptions.Item>
                    <Descriptions.Item label="令牌 ID">{token?.id ?? '—'}</Descriptions.Item>
                    <Descriptions.Item label="最近使用">
                        {formatDateTime(token?.last_used_at)}
                    </Descriptions.Item>
                    <Descriptions.Item label="过期时间">
                        {formatDateTime(token?.expires_at)}
                    </Descriptions.Item>
                    <Descriptions.Item label="令牌权限" span={2}>
                        {token?.abilities.join('、') ?? '—'}
                    </Descriptions.Item>
                </Descriptions>
            </Card>
        </div>
    );
}
