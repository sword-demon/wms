import { Spin } from 'antd';
import type { ReactElement } from 'react';
import { Navigate, useLocation } from 'react-router';
import { useAuth } from '../context/AuthContext';

/**
 * 路由守卫：未登录时跳转登录页，并记住来源地址。
 */
export function ProtectedRoute({ children }: { children: ReactElement }) {
    const { isAuthenticated, loading } = useAuth();
    const location = useLocation();

    if (loading) {
        return (
            <div className="flex h-screen w-full items-center justify-center">
                <Spin size="large" description="正在校验登录状态..." />
            </div>
        );
    }

    if (!isAuthenticated) {
        return <Navigate to="/login" replace state={{ from: location.pathname }} />;
    }

    return children;
}

/**
 * 登录页守卫：已登录时直接进入后台。
 */
export function GuestRoute({ children }: { children: ReactElement }) {
    const { isAuthenticated, loading } = useAuth();

    if (loading) {
        return (
            <div className="flex h-screen w-full items-center justify-center">
                <Spin size="large" />
            </div>
        );
    }

    if (isAuthenticated) {
        return <Navigate to="/dashboard" replace />;
    }

    return children;
}
