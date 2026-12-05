import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { App as AntdApp, ConfigProvider } from 'antd';
import zhCN from 'antd/locale/zh_CN';
import dayjs from 'dayjs';
import 'dayjs/locale/zh-cn';
import { RouterProvider } from 'react-router';
import { AuthProvider } from './context/AuthContext';
import { router } from './router';
import './index.css';

dayjs.locale('zh-cn');

const container = document.getElementById('root');

if (!container) {
    throw new Error('找不到 #root 挂载节点');
}

createRoot(container).render(
    <StrictMode>
        <ConfigProvider
            locale={zhCN}
            theme={{
                token: {
                    colorPrimary: '#1677ff',
                    borderRadius: 8,
                },
            }}
        >
            <AntdApp>
                <AuthProvider>
                    <RouterProvider router={router} />
                </AuthProvider>
            </AntdApp>
        </ConfigProvider>
    </StrictMode>,
);
