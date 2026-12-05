import type {
    ApiEnvelope,
    ApiErrorPayload,
    EmptyData,
    PaginatedResult,
    PaginationMeta,
} from './types';

const API_BASE_URL = (import.meta.env.VITE_API_BASE_URL || '/api/v1').replace(/\/$/, '');

export const TOKEN_STORAGE_KEY = 'wms.access_token';

/**
 * 后端返回的业务错误。
 *
 * errors 可能是扁平的 { field: [msg] }，也可能是嵌套的 { lines: { 0: { field: [msg] } } }。
 */
export class ApiError extends Error {
    readonly status: number;
    readonly errors: Record<string, unknown>;

    constructor(message: string, status: number, errors: Record<string, unknown> = {}) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.errors = errors;
    }

    /** 取某个字段的第一条错误，便于表单展示。 */
    fieldError(field: string): string | undefined {
        const value = this.errors[field];

        return Array.isArray(value) && typeof value[0] === 'string' ? value[0] : undefined;
    }
}

type UnauthorizedHandler = () => void;

let unauthorizedHandler: UnauthorizedHandler | null = null;

/**
 * 注册 401 回调：令牌失效时由 AuthContext 清理登录态。
 */
export function onUnauthorized(handler: UnauthorizedHandler): void {
    unauthorizedHandler = handler;
}

export function getToken(): string | null {
    return localStorage.getItem(TOKEN_STORAGE_KEY);
}

export function setToken(token: string | null): void {
    if (token) {
        localStorage.setItem(TOKEN_STORAGE_KEY, token);
        return;
    }

    localStorage.removeItem(TOKEN_STORAGE_KEY);
}

/**
 * 把查询参数拼成查询串；空值、undefined、null 直接忽略。
 */
export function toQueryString(params?: Record<string, unknown>): string {
    if (!params) {
        return '';
    }

    const search = new URLSearchParams();

    for (const [key, value] of Object.entries(params)) {
        if (value === undefined || value === null || value === '') {
            continue;
        }

        search.append(key, String(value));
    }

    const query = search.toString();

    return query === '' ? '' : `?${query}`;
}

function buildHeaders(init: RequestInit): Headers {
    const headers = new Headers(init.headers);
    headers.set('Accept', 'application/json');

    if (init.body !== undefined && !headers.has('Content-Type')) {
        headers.set('Content-Type', 'application/json');
    }

    const token = getToken();

    if (token) {
        headers.set('Authorization', `Bearer ${token}`);
    }

    return headers;
}

function toApiError(status: number, payload: ApiErrorPayload | null): ApiError {
    return new ApiError(
        payload?.message || `请求失败（HTTP ${status}）`,
        status,
        payload?.errors ?? {},
    );
}

async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
    const headers = buildHeaders(init);
    const token = getToken();

    let response: Response;
    try {
        response = await fetch(`${API_BASE_URL}${path}`, { ...init, headers });
    } catch {
        throw new ApiError('网络异常，请确认后端服务已启动', 0);
    }

    const payload = (await response.json().catch(() => null)) as
        | ApiEnvelope<T>
        | ApiErrorPayload
        | null;

    if (!response.ok || payload === null || payload.success === false) {
        const errorPayload = payload as ApiErrorPayload | null;

        // 登录接口本身的 401 不算登录态失效，只有携带令牌时才触发登出。
        if (response.status === 401 && token) {
            unauthorizedHandler?.();
        }

        throw toApiError(response.status, errorPayload);
    }

    return payload.data;
}

/**
 * 列表接口：同时取回 data 与 meta（分页信息）。
 */
async function requestPaginated<T>(
    path: string,
    params?: Record<string, unknown>,
): Promise<PaginatedResult<T>> {
    const headers = buildHeaders({ method: 'GET' });

    let response: Response;
    try {
        response = await fetch(`${API_BASE_URL}${path}${toQueryString(params)}`, {
            method: 'GET',
            headers,
        });
    } catch {
        throw new ApiError('网络异常，请确认后端服务已启动', 0);
    }

    const payload = (await response.json().catch(() => null)) as
        | (ApiEnvelope<T[]> & { meta?: PaginationMeta })
        | ApiErrorPayload
        | null;

    if (!response.ok || payload === null || payload.success === false) {
        const errorPayload = payload as ApiErrorPayload | null;

        if (response.status === 401 && getToken()) {
            unauthorizedHandler?.();
        }

        throw toApiError(response.status, errorPayload);
    }

    const listPayload = payload as ApiEnvelope<T[]> & { meta?: PaginationMeta };

    return {
        data: listPayload.data ?? [],
        meta: listPayload.meta ?? { page: 1, per_page: 20, total: 0, last_page: 1 },
    };
}

/**
 * 下载二进制文件（报表 CSV 导出），直接触发浏览器下载。
 */
export async function downloadFile(
    path: string,
    filename: string,
    params?: Record<string, unknown>,
): Promise<void> {
    const headers = new Headers();
    headers.set('Accept', 'text/csv,application/octet-stream');

    const token = getToken();

    if (token) {
        headers.set('Authorization', `Bearer ${token}`);
    }

    let response: Response;
    try {
        response = await fetch(`${API_BASE_URL}${path}${toQueryString(params)}`, { headers });
    } catch {
        throw new ApiError('网络异常，请确认后端服务已启动', 0);
    }

    if (!response.ok) {
        const payload = (await response.json().catch(() => null)) as ApiErrorPayload | null;

        if (response.status === 401 && token) {
            unauthorizedHandler?.();
        }

        throw toApiError(response.status, payload);
    }

    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

function withBody(body: unknown): Pick<RequestInit, 'body'> {
    return body === undefined ? {} : { body: JSON.stringify(body) };
}

export const http = {
    get: <T>(path: string, params?: Record<string, unknown>): Promise<T> =>
        request<T>(`${path}${toQueryString(params)}`, { method: 'GET' }),
    getPaginated: <T>(
        path: string,
        params?: Record<string, unknown>,
    ): Promise<PaginatedResult<T>> => requestPaginated<T>(path, params),
    post: <T = EmptyData>(path: string, body?: unknown): Promise<T> =>
        request<T>(path, { method: 'POST', ...withBody(body) }),
    put: <T = EmptyData>(path: string, body?: unknown): Promise<T> =>
        request<T>(path, { method: 'PUT', ...withBody(body) }),
    delete: <T = EmptyData>(path: string): Promise<T> => request<T>(path, { method: 'DELETE' }),
};
