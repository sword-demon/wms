/**
 * 权限码与模块前缀。
 *
 * 完整清单由后端 GET /permissions 返回（app/Support/Permissions.php），
 * 这里只声明前端会用到的前缀，避免各处硬编码字符串。
 */
export const PERMISSION_PREFIX = {
    warehouse: 'basic.warehouse',
    location: 'basic.location',
    item: 'basic.item',
    category: 'basic.category',
    partner: 'basic.partner',
    inbound: 'inbound.order',
    outbound: 'outbound.order',
    move: 'stock.move',
    transfer: 'stock.transfer',
    stocktake: 'stocktake.order',
    balance: 'stock.balance',
    ledger: 'stock.ledger',
    opening: 'stock.opening',
    reportBalance: 'report.balance',
    reportInbound: 'report.inbound',
    reportOutbound: 'report.outbound',
    reportStocktake: 'report.stocktake',
    user: 'system.user',
    role: 'system.role',
    audit: 'system.audit',
    param: 'system.param',
} as const;

export type PermissionPrefix = (typeof PERMISSION_PREFIX)[keyof typeof PERMISSION_PREFIX];

export type PermissionAction =
    | 'view'
    | 'create'
    | 'update'
    | 'approve'
    | 'void'
    | 'disable'
    | 'import'
    | 'manage'
    | 'reset-password';

export function permission(prefix: string, action: PermissionAction): string {
    return `${prefix}.${action}`;
}
