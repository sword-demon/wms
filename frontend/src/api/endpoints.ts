import { downloadFile, http } from './client';
import type {
    AccessToken,
    DashboardSummary,
    Document,
    ImportResult,
    InTransitRow,
    Item,
    ItemCategory,
    Location,
    LoginPayload,
    LoginResult,
    MeResult,
    OutboundSuggestionResult,
    PaginatedResult,
    Partner,
    PermissionGroup,
    ReportBalanceRow,
    ReportMovementRow,
    Role,
    StockBalance,
    StockTransaction,
    UpdatePasswordPayload,
    UpdateProfilePayload,
    User,
    Warehouse,
    Zone,
} from './types';

export const authApi = {
    login: (payload: LoginPayload): Promise<LoginResult> =>
        http.post<LoginResult>('/auth/login', payload),
    me: (): Promise<MeResult> => http.get<MeResult>('/auth/me'),
    logout: (): Promise<Record<string, unknown>> => http.post('/auth/logout'),
    logoutAll: (): Promise<Record<string, unknown>> => http.post('/auth/logout-all'),
    tokens: (): Promise<{ tokens: AccessToken[] }> => http.get('/auth/tokens'),
    revokeToken: (id: number): Promise<Record<string, unknown>> =>
        http.delete(`/auth/tokens/${id}`),
};

export const profileApi = {
    update: (payload: UpdateProfilePayload): Promise<{ user: User }> =>
        http.put('/profile', payload),
    updatePassword: (payload: UpdatePasswordPayload): Promise<Record<string, unknown>> =>
        http.put('/profile/password', payload),
};

export const dashboardApi = {
    summary: (): Promise<DashboardSummary> => http.get<DashboardSummary>('/dashboard/summary'),
};

/* -------------------------------------------------------------------------- */
/* 基础数据                                                                     */
/* -------------------------------------------------------------------------- */

export interface WarehousePayload {
    code: string;
    name: string;
}

export const warehouseApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Warehouse>> =>
        http.getPaginated<Warehouse>('/warehouses', params),
    create: (payload: WarehousePayload): Promise<{ warehouse: Warehouse }> =>
        http.post('/warehouses', payload),
    update: (id: number, payload: WarehousePayload): Promise<{ warehouse: Warehouse }> =>
        http.put(`/warehouses/${id}`, payload),
    disable: (id: number): Promise<{ warehouse: Warehouse }> =>
        http.post(`/warehouses/${id}/disable`),
};

export interface ZonePayload {
    warehouse_id: number;
    code: string;
    name: string;
}

export const zoneApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Zone>> =>
        http.getPaginated<Zone>('/zones', params),
    create: (payload: ZonePayload): Promise<{ zone: Zone }> => http.post('/zones', payload),
    update: (id: number, payload: ZonePayload): Promise<{ zone: Zone }> =>
        http.put(`/zones/${id}`, payload),
    disable: (id: number): Promise<{ zone: Zone }> => http.post(`/zones/${id}/disable`),
};

export interface LocationPayload {
    warehouse_id: number;
    zone_id: number | null;
    code: string;
}

export interface LocationImportRow {
    warehouse_code: string;
    zone_code?: string | null;
    code: string;
}

export const locationApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Location>> =>
        http.getPaginated<Location>('/locations', params),
    create: (payload: LocationPayload): Promise<{ location: Location }> =>
        http.post('/locations', payload),
    update: (id: number, payload: LocationPayload): Promise<{ location: Location }> =>
        http.put(`/locations/${id}`, payload),
    disable: (id: number): Promise<{ location: Location }> =>
        http.post(`/locations/${id}/disable`),
    import: (rows: LocationImportRow[]): Promise<ImportResult> =>
        http.post('/locations/import', { rows }),
};

export interface ItemCategoryPayload {
    name: string;
}

export const itemCategoryApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<ItemCategory>> =>
        http.getPaginated<ItemCategory>('/item-categories', params),
    create: (payload: ItemCategoryPayload): Promise<{ category: ItemCategory }> =>
        http.post('/item-categories', payload),
    update: (id: number, payload: ItemCategoryPayload): Promise<{ category: ItemCategory }> =>
        http.put(`/item-categories/${id}`, payload),
    disable: (id: number): Promise<{ category: ItemCategory }> =>
        http.post(`/item-categories/${id}/disable`),
};

export interface ItemPayload {
    sku: string;
    name: string;
    category_id: number | null;
    barcode: string | null;
    unit: string;
    is_expiry_managed: boolean;
}

export interface ItemImportRow {
    sku: string;
    name: string;
    category_name?: string | null;
    barcode?: string | null;
    unit: string;
    is_expiry_managed?: boolean;
}

export const itemApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Item>> =>
        http.getPaginated<Item>('/items', params),
    create: (payload: ItemPayload): Promise<{ item: Item }> => http.post('/items', payload),
    update: (id: number, payload: ItemPayload): Promise<{ item: Item }> =>
        http.put(`/items/${id}`, payload),
    disable: (id: number): Promise<{ item: Item }> => http.post(`/items/${id}/disable`),
    import: (rows: ItemImportRow[]): Promise<ImportResult> => http.post('/items/import', { rows }),
};

export interface PartnerPayload {
    code: string;
    name: string;
    type: string;
    contact: string | null;
}

export const partnerApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Partner>> =>
        http.getPaginated<Partner>('/partners', params),
    create: (payload: PartnerPayload): Promise<{ partner: Partner }> =>
        http.post('/partners', payload),
    update: (id: number, payload: PartnerPayload): Promise<{ partner: Partner }> =>
        http.put(`/partners/${id}`, payload),
    disable: (id: number): Promise<{ partner: Partner }> =>
        http.post(`/partners/${id}/disable`),
};

/* -------------------------------------------------------------------------- */
/* 单据                                                                         */
/* -------------------------------------------------------------------------- */

export interface DocumentLinePayload {
    item_id: number;
    lot_id?: number | null;
    lot_no?: string | null;
    production_date?: string | null;
    expiry_date?: string | null;
    location_id: number;
    to_location_id?: number | null;
    quantity: string | number;
    remark?: string | null;
}

export interface DocumentPayload {
    doc_type: string;
    biz_type?: string | null;
    warehouse_id: number;
    target_warehouse_id?: number | null;
    partner_id?: number | null;
    remark?: string | null;
    lines: DocumentLinePayload[];
}

export interface TransferPayload {
    warehouse_id: number;
    target_warehouse_id: number;
    remark?: string | null;
    lines: DocumentLinePayload[];
}

export const documentApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Document>> =>
        http.getPaginated<Document>('/documents', params),
    show: (id: number): Promise<{ document: Document }> => http.get(`/documents/${id}`),
    create: (payload: DocumentPayload): Promise<{ document: Document }> =>
        http.post('/documents', payload),
    update: (id: number, payload: DocumentPayload): Promise<{ document: Document }> =>
        http.put(`/documents/${id}`, payload),
    approve: (id: number): Promise<{ document: Document }> =>
        http.post(`/documents/${id}/approve`),
    void: (id: number): Promise<{ document: Document }> => http.post(`/documents/${id}/void`),
};

export const transferApi = {
    create: (payload: TransferPayload): Promise<{ document: Document }> =>
        http.post('/transfers', payload),
    approve: (id: number): Promise<{ document: Document }> =>
        http.post(`/transfers/${id}/approve`),
    void: (id: number): Promise<{ document: Document }> => http.post(`/transfers/${id}/void`),
};

/* -------------------------------------------------------------------------- */
/* 库存                                                                         */
/* -------------------------------------------------------------------------- */

export interface OpeningImportRow {
    warehouse_code: string;
    location_code: string;
    item_sku: string;
    lot_no: string;
    production_date?: string | null;
    expiry_date?: string | null;
    quantity: string | number;
}

export const stockApi = {
    balances: (params?: Record<string, unknown>): Promise<PaginatedResult<StockBalance>> =>
        http.getPaginated<StockBalance>('/stock/balances', params),
    ledger: (params?: Record<string, unknown>): Promise<PaginatedResult<StockTransaction>> =>
        http.getPaginated<StockTransaction>('/stock/ledger', params),
    outboundSuggestions: (
        params: { warehouse_id: number; item_id?: number; quantity?: string },
    ): Promise<OutboundSuggestionResult> => http.get('/stock/outbound-suggestions', params),
    inTransit: (params?: Record<string, unknown>): Promise<PaginatedResult<InTransitRow>> =>
        http.getPaginated<InTransitRow>('/stock/in-transit', params),
    importOpening: (rows: OpeningImportRow[]): Promise<{ documents: Document[] }> =>
        http.post('/stock/opening-import', { rows }),
};

/* -------------------------------------------------------------------------- */
/* 报表                                                                         */
/* -------------------------------------------------------------------------- */

export type ReportKind = 'balance' | 'inbound' | 'outbound' | 'stocktake';

export const reportApi = {
    balance: (params?: Record<string, unknown>): Promise<PaginatedResult<ReportBalanceRow>> =>
        http.getPaginated<ReportBalanceRow>('/reports/balance', params),
    inbound: (params?: Record<string, unknown>): Promise<PaginatedResult<ReportMovementRow>> =>
        http.getPaginated<ReportMovementRow>('/reports/inbound', params),
    outbound: (params?: Record<string, unknown>): Promise<PaginatedResult<ReportMovementRow>> =>
        http.getPaginated<ReportMovementRow>('/reports/outbound', params),
    stocktake: (params?: Record<string, unknown>): Promise<PaginatedResult<Record<string, never>>> =>
        http.getPaginated<Record<string, never>>('/reports/stocktake', params),
    exportCsv: (kind: ReportKind, params?: Record<string, unknown>): Promise<void> =>
        downloadFile(
            `/reports/${kind}`,
            `${kind}-${new Date().toISOString().slice(0, 10).replace(/-/g, '')}.csv`,
            { ...params, export: 'csv' },
        ),
};

/* -------------------------------------------------------------------------- */
/* 系统管理                                                                     */
/* -------------------------------------------------------------------------- */

export interface UserPayload {
    name: string;
    email: string;
    password?: string;
    role_id: number;
    warehouse_ids: number[];
}

export const userApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<User>> =>
        http.getPaginated<User>('/users', params),
    create: (payload: UserPayload): Promise<{ user: User }> => http.post('/users', payload),
    update: (id: number, payload: UserPayload): Promise<{ user: User }> =>
        http.put(`/users/${id}`, payload),
    disable: (id: number): Promise<{ user: User }> => http.post(`/users/${id}/disable`),
    resetPassword: (id: number, password: string): Promise<Record<string, unknown>> =>
        http.post(`/users/${id}/reset-password`, { password }),
};

export interface RolePayload {
    code?: string;
    name: string;
    description: string | null;
    permissions: string[];
}

export const roleApi = {
    list: (params?: Record<string, unknown>): Promise<PaginatedResult<Role>> =>
        http.getPaginated<Role>('/roles', params),
    create: (payload: RolePayload): Promise<{ role: Role }> => http.post('/roles', payload),
    update: (id: number, payload: RolePayload): Promise<{ role: Role }> =>
        http.put(`/roles/${id}`, payload),
    permissions: (): Promise<{ groups: Record<string, PermissionGroup> }> =>
        http.get('/permissions'),
};
