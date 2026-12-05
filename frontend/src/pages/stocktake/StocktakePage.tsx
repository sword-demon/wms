import { Alert, Button, Result } from 'antd';
import { useNavigate } from 'react-router';

/**
 * 盘点管理：第二阶段提供。
 */
export function StocktakePage() {
    const navigate = useNavigate();

    return (
        <div className="flex flex-col gap-4">
            <Result
                status="info"
                title="盘点管理将在第二阶段提供"
                subTitle="当前版本已预留盘点单与盘点报表的菜单入口，盘点相关功能尚未开放。"
                extra={
                    <Button type="primary" onClick={() => navigate('/dashboard', { replace: true })}>
                        返回仪表盘
                    </Button>
                }
            />
            <Alert
                type="info"
                showIcon
                title="已规划的能力"
                description="盘点单新建与录入实盘数量、盘点差异自动生成入库单或出库单、盘点报表导出。"
            />
        </div>
    );
}
