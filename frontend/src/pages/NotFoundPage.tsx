import { Button, Result } from 'antd';
import { useNavigate } from 'react-router';

export function NotFoundPage() {
    const navigate = useNavigate();

    return (
        <div className="flex min-h-screen items-center justify-center">
            <Result
                status="404"
                title="404"
                subTitle="抱歉，你访问的页面不存在。"
                extra={
                    <Button type="primary" onClick={() => navigate('/dashboard', { replace: true })}>
                        返回首页
                    </Button>
                }
            />
        </div>
    );
}
