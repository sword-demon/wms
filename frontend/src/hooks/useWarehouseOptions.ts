import { useMemo } from 'react';
import { warehouseApi } from '../api/endpoints';
import { useAuth } from '../context/AuthContext';
import { useRemoteOptions } from './useRemoteOptions';
import type { LookupOption } from './useRemoteOptions';

/**
 * 仓库下拉选项。
 *
 * 普通用户直接使用 /auth/me 返回的授权仓库（不依赖"查看仓库"权限）；
 * 超级管理员没有授权记录，改为查询仓库列表接口。
 */
export function useWarehouseOptions(): LookupOption[] {
    const { isSuperAdmin, warehouses } = useAuth();

    const remote = useRemoteOptions(
        (params) => warehouseApi.list(params),
        (row) => ({ label: `${row.code} ${row.name}`, value: row.id }),
    );

    return useMemo(() => {
        if (!isSuperAdmin && warehouses.length > 0) {
            return warehouses.map((warehouse) => ({
                label: `${warehouse.code} ${warehouse.name}`,
                value: warehouse.id,
            }));
        }

        return remote.options;
    }, [isSuperAdmin, remote.options, warehouses]);
}
