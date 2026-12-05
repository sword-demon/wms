import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { authApi } from '../api/endpoints';
import { ApiError, getToken, onUnauthorized, setToken } from '../api/client';
import type { AccessToken, User, Warehouse } from '../api/types';
import { detectDeviceName } from '../lib/format';

interface AuthState {
    user: User | null;
    token: AccessToken | null;
    /** 启动时是否仍在用本地令牌换取用户信息。 */
    loading: boolean;
}

interface AuthContextValue extends AuthState {
    isAuthenticated: boolean;
    /** 当前用户的权限码清单。 */
    permissions: string[];
    /** 是否超级管理员（拥有全部权限码并绕过仓库授权）。 */
    isSuperAdmin: boolean;
    /** 当前用户授权的仓库。 */
    warehouses: Warehouse[];
    /** 判断当前用户是否拥有某个权限码。 */
    hasPermission: (code: string) => boolean;
    login: (email: string, password: string) => Promise<void>;
    logout: () => Promise<void>;
    logoutAll: () => Promise<void>;
    refresh: () => Promise<void>;
    updateUser: (user: User) => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

const ANONYMOUS: AuthState = { user: null, token: null, loading: false };

export function AuthProvider({ children }: { children: ReactNode }) {
    const [state, setState] = useState<AuthState>(() => ({
        user: null,
        token: null,
        loading: getToken() !== null,
    }));

    const clear = useCallback(() => {
        setToken(null);
        setState(ANONYMOUS);
    }, []);

    const refresh = useCallback(async () => {
        if (!getToken()) {
            setState(ANONYMOUS);
            return;
        }

        try {
            const data = await authApi.me();
            setState({ user: data.user, token: data.token, loading: false });
        } catch (error) {
            // 只有令牌失效（401）才清空登录态；限流、服务器错误或网络异常属于临时故障，
            // 保留令牌与已有登录态，只结束加载，避免刷新页面就被踢出登录。
            if (error instanceof ApiError && error.status === 401) {
                clear();
                return;
            }

            setState((previous) => ({ ...previous, loading: false }));
        }
    }, [clear]);

    useEffect(() => {
        onUnauthorized(clear);
        void refresh();
    }, [clear, refresh]);

    const login = useCallback(
        async (email: string, password: string) => {
            const result = await authApi.login({
                email,
                password,
                device_name: detectDeviceName(),
            });

            setToken(result.token);
            setState({ user: result.user, token: null, loading: false });
            await refresh();
        },
        [refresh],
    );

    const logout = useCallback(async () => {
        try {
            await authApi.logout();
        } finally {
            clear();
        }
    }, [clear]);

    const logoutAll = useCallback(async () => {
        try {
            await authApi.logoutAll();
        } finally {
            clear();
        }
    }, [clear]);

    const updateUser = useCallback((user: User) => {
        // 部分接口（如更新个人资料）返回的用户对象不含角色与权限，
        // 这里做合并，避免把已有的角色、仓库与权限覆盖掉。
        setState((previous) => ({
            ...previous,
            user: previous.user
                ? {
                      ...previous.user,
                      ...user,
                      role: user.role ?? previous.user.role,
                      warehouses: user.warehouses ?? previous.user.warehouses,
                      permissions: user.permissions ?? previous.user.permissions,
                  }
                : user,
        }));
    }, []);

    const isSuperAdmin = state.user?.role?.is_super === true;
    const permissions = useMemo(() => state.user?.permissions ?? [], [state.user]);
    const warehouses = useMemo(() => state.user?.warehouses ?? [], [state.user]);

    const hasPermission = useCallback(
        (code: string) => isSuperAdmin || permissions.includes(code),
        [isSuperAdmin, permissions],
    );

    const value = useMemo<AuthContextValue>(
        () => ({
            ...state,
            isAuthenticated: state.user !== null,
            permissions,
            isSuperAdmin,
            warehouses,
            hasPermission,
            login,
            logout,
            logoutAll,
            refresh,
            updateUser,
        }),
        [
            state,
            permissions,
            isSuperAdmin,
            warehouses,
            hasPermission,
            login,
            logout,
            logoutAll,
            refresh,
            updateUser,
        ],
    );

    return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
    const context = useContext(AuthContext);

    if (!context) {
        throw new Error('useAuth 必须在 AuthProvider 内部使用');
    }

    return context;
}
