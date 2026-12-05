import type { Document, StocktakeScopeType } from '../api/types';

export interface ScopeOption {
    value: StocktakeScopeType;
    label: string;
}

/** 盘点范围类型（与后端 StocktakeScope 枚举一致）。 */
export const STOCKTAKE_SCOPE_OPTIONS: ScopeOption[] = [
    { value: 'warehouse', label: '全仓' },
    { value: 'zone', label: '按库区' },
    { value: 'location', label: '按库位' },
    { value: 'item', label: '按商品' },
    { value: 'moved', label: '动碰盘点' },
];

/** 范围载荷里承载 id 列表的字段名；全仓与动碰盘点没有 id 列表。 */
const PAYLOAD_KEYS: Record<StocktakeScopeType, string | null> = {
    warehouse: null,
    zone: 'zone_ids',
    location: 'location_ids',
    item: 'item_ids',
    moved: null,
};

export function scopeLabel(scope: StocktakeScopeType | null): string {
    if (!scope) {
        return '—';
    }

    return STOCKTAKE_SCOPE_OPTIONS.find((option) => option.value === scope)?.label ?? scope;
}

/** 盘点范围的中文描述，如「按库区（3 项）」。 */
export function scopeSummary(document: Document): string {
    const scope = document.scope_type;

    if (!scope) {
        return '—';
    }

    const label = document.scope_type_label ?? scopeLabel(scope);

    if (scope === 'moved') {
        return label;
    }

    const key = PAYLOAD_KEYS[scope];
    const ids = key ? document.scope_payload?.[key] : null;

    if (!Array.isArray(ids)) {
        return label;
    }

    return `${label}（${ids.length} 项）`;
}
