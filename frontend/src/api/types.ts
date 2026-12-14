/**
 * 后端统一返回结构：{ success, message, data }。
 */
export interface ApiEnvelope<T> {
    success: boolean;
    message: string | null;
    data: T;
}

export interface ApiErrorPayload {
    success: false;
    message: string;
    errors?: Record<string, unknown>;
}

export type EmptyData = Record<string, unknown>;

/**
 * 列表接口的分页信息（后端 meta 字段）。
 */
export interface PaginationMeta {
    page: number;
    per_page: number;
    total: number;
    last_page: number;
}

export interface PaginatedResult<T> {
    data: T[];
    meta: PaginationMeta;
}

export type DocumentType = 'inbound' | 'outbound' | 'move' | 'transfer' | 'stocktake';

export type DocumentStatus = 'draft' | 'counting' | 'approved' | 'voided';

/** 盘点范围：决定创建盘点单时快照抓取哪些库存余额。 */
export type StocktakeScopeType = 'warehouse' | 'zone' | 'location' | 'item' | 'moved';

export type PartnerType = 'supplier' | 'customer' | 'department' | 'other';

export interface Role {
    id: number;
    code: string;
    name: string;
    description: string | null;
    is_super: boolean;
    permissions?: string[];
    created_at: string | null;
}

export interface Warehouse {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export interface Zone {
    id: number;
    warehouse_id: number;
    code: string;
    name: string;
    is_active: boolean;
    warehouse?: Warehouse | null;
    created_at: string | null;
}

export interface Location {
    id: number;
    warehouse_id: number;
    zone_id: number | null;
    code: string;
    is_active: boolean;
    warehouse?: Warehouse | null;
    zone?: Zone | null;
    created_at: string | null;
}

export interface LocationRecommendation {
    location_id: number;
    location_code: string;
    available_quantity: string | null;
    excluded_reason: string | null;
    strategy: string;
}

export interface ItemCategory {
    id: number;
    name: string;
    is_active: boolean;
    created_at: string | null;
}

export interface Item {
    id: number;
    sku: string;
    name: string;
    category_id: number | null;
    barcode: string | null;
    unit: string;
    is_expiry_managed: boolean;
    is_active: boolean;
    category?: ItemCategory | null;
    created_at: string | null;
}

export interface Partner {
    id: number;
    code: string;
    name: string;
    type: PartnerType;
    type_label: string;
    contact: string | null;
    is_active: boolean;
    created_at: string | null;
}

export interface User {
    id: number;
    name: string;
    email: string;
    is_active: boolean;
    email_verified_at: string | null;
    created_at: string | null;
    updated_at: string | null;
    /** 登录接口不返回角色，只有 /auth/me 与用户列表才带。 */
    role?: Role | null;
    warehouses?: Warehouse[];
    permissions?: string[];
}

export interface AccessToken {
    id: number;
    name: string;
    abilities: string[];
    is_current?: boolean;
    last_used_at: string | null;
    expires_at: string | null;
    created_at?: string | null;
}

export interface LoginPayload {
    email: string;
    password: string;
    device_name: string;
}

export interface LoginResult {
    token: string;
    token_type: string;
    expires_at: string | null;
    user: User;
}

export interface MeResult {
    user: User;
    token: AccessToken;
}

export interface UpdateProfilePayload {
    name: string;
    email: string;
}

export interface UpdatePasswordPayload {
    current_password: string;
    password: string;
    password_confirmation: string;
}

export interface DashboardStat {
    key: string;
    label: string;
    value: number;
}

export interface DashboardSummary {
    user: User;
    stats: DashboardStat[];
    /** 效期预警提前天数（批次到期日在今天加该天数之内算临期）。 */
    expiry_warning_days: number;
}

/**
 * 批次信息（资源里内嵌的 lot 结构）。
 */
export interface Lot {
    id: number;
    lot_no: string;
    production_date?: string | null;
    expiry_date?: string | null;
}

export interface DocumentLine {
    id: number;
    item_id: number;
    lot_id: number | null;
    location_id: number;
    to_location_id: number | null;
    quantity: string;
    snapshot_quantity: string | null;
    counted_quantity: string | null;
    remark: string | null;
    recommendation_decisions?: Array<{
        id: number;
        type: 'location' | 'lot';
        recommended: Record<string, number | string | null>;
        selected: Record<string, number | string | null>;
        actor_id: number;
        override_reason: string | null;
        created_at: string;
    }>;
    reservations?: Array<{ id: number; quantity: string; status: string; expires_at: string }>;
    item?: Item | null;
    lot?: Lot | null;
    location?: Location | null;
    to_location?: Location | null;
}

export interface DocumentChild {
    id: number;
    doc_no: string;
    doc_type: DocumentType;
    status: DocumentStatus;
    status_label: string;
    warehouse_id: number;
}

export interface Document {
    id: number;
    doc_no: string;
    doc_type: DocumentType;
    doc_type_label: string;
    biz_type: string | null;
    biz_type_label: string | null;
    status: DocumentStatus;
    status_label: string;
    warehouse_id: number;
    target_warehouse_id: number | null;
    partner_id: number | null;
    source_document_id: number | null;
    is_opening: boolean;
    /** 盘点单：是否盲盘（录入时不显示快照数量）。 */
    is_blind: boolean;
    /** 盘点单：盘点范围类型，非盘点单为 null。 */
    scope_type: StocktakeScopeType | null;
    /** 盘点单：盘点范围的中文名。 */
    scope_type_label: string | null;
    /** 盘点单：范围载荷（如 { zone_ids: [1,2] }）。 */
    scope_payload: Record<string, unknown> | null;
    /** 盘点单：动碰盘点的起止时间。 */
    moved_from: string | null;
    moved_to: string | null;
    remark: string | null;
    approved_at: string | null;
    voided_at: string | null;
    created_at: string | null;
    warehouse?: Warehouse | null;
    target_warehouse?: Warehouse | null;
    partner?: Partner | null;
    creator?: { id: number; name: string } | null;
    approver?: { id: number; name: string } | null;
    voider?: { id: number; name: string } | null;
    source_document?: { id: number; doc_no: string; doc_type: DocumentType } | null;
    generated_documents?: DocumentChild[];
    lines?: DocumentLine[];
    recommendation_decisions?: Array<{
        id: number;
        document_line_id: number | null;
        type: 'location' | 'lot';
        recommended: Record<string, number | string | null>;
        selected: Record<string, number | string | null>;
        actor_id: number;
        override_reason: string | null;
        created_at: string;
    }>;
}

export interface StockBalance {
    id: number;
    warehouse_id: number;
    location_id: number;
    item_id: number;
    lot_id: number;
    quantity: string;
    warehouse?: Warehouse | null;
    location?: Location | null;
    item?: Item | null;
    lot?: Lot | null;
}

export interface StockTransaction {
    id: number;
    warehouse_id: number;
    location_id: number;
    item_id: number;
    lot_id: number;
    quantity_before: string;
    quantity_change: string;
    quantity_after: string;
    document_id: number | null;
    document_line_id: number | null;
    operator_id: number | null;
    created_at: string;
    warehouse?: Warehouse | null;
    location?: Location | null;
    item?: Item | null;
    lot?: Lot | null;
    document?: {
        id: number;
        doc_no: string;
        doc_type: DocumentType;
        biz_type: string | null;
    } | null;
    operator?: { id: number; name: string } | null;
}

export interface OutboundSuggestionRow {
    stock_balance_id: number;
    item_id: number;
    item_sku: string;
    item_name: string;
    lot_id: number;
    lot_no: string;
    expiry_date: string | null;
    location_id: number;
    location_code: string;
    available_quantity: string;
    suggested_quantity: string;
    inbound_at: string | null;
}

export interface StockReservation {
    id: number;
    document_line_id: number;
    quantity: string;
    status: string;
    expires_at: string;
}

export interface OutboundSuggestionResult {
    strategy: string;
    explanation: string;
    requested_quantity: string | null;
    shortage: string | null;
    rows: OutboundSuggestionRow[];
}

export interface InTransitRow {
    transfer_id: number;
    transfer_no: string;
    source_warehouse: { id: number; code: string; name: string };
    target_warehouse: { id: number; code: string; name: string } | null;
    outbound_doc_no: string | null;
    inbound_doc_no: string | null;
    approved_at: string | null;
    lines: DocumentLine[];
}

export interface ReportBalanceRow {
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    item_id: number;
    item_sku: string;
    item_name: string;
    unit: string;
    lot_id: number;
    lot_no: string;
    expiry_date: string | null;
    location_count: number;
    quantity: string;
}

export interface ReportMovementRow {
    occurred_at: string;
    doc_no: string;
    biz_type: string | null;
    is_opening: boolean;
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    location_code: string;
    item_id: number;
    item_sku: string;
    item_name: string;
    lot_no: string;
    quantity: string;
}

/**
 * 盘点报表行（GET /reports/stocktake）。
 */
export interface ReportStocktakeRow {
    document_id: number;
    doc_no: string;
    status: DocumentStatus;
    status_label: string;
    warehouse_id: number;
    warehouse_code: string;
    warehouse_name: string;
    location_code: string;
    item_id: number;
    item_sku: string;
    item_name: string;
    lot_no: string;
    snapshot_quantity: string | null;
    counted_quantity: string | null;
    difference: string | null;
    created_at: string | null;
    approved_at: string | null;
}

/**
 * 审计日志行（GET /audit-logs）。
 */
export interface AuditLogRow {
    id: number;
    user: { id: number; name: string; email: string } | null;
    action: string;
    action_label: string;
    target_type: string | null;
    target_id: number | null;
    payload: Record<string, unknown> | null;
    ip: string | null;
    created_at: string;
}

/**
 * 系统参数（GET /params）。
 */
export interface SystemParamRow {
    key: string;
    label: string;
    description: string;
    type: 'int' | 'bool';
    value: number | boolean;
    default: number | boolean;
    min: number | null;
    max: number | null;
}

/**
 * 权限分组（GET /permissions 返回 groups）。
 */
export interface PermissionGroup {
    label: string;
    items: Record<string, string>;
}

export interface ImportSkipRow {
    row: number;
    [key: string]: string | number;
    reason: string;
}

export interface ImportResult {
    created: number;
    skipped: ImportSkipRow[];
}
