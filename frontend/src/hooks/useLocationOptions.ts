import { useCallback, useEffect, useState } from 'react';
import { locationApi } from '../api/endpoints';
import type { LookupOption } from './useRemoteOptions';

export interface UseLocationOptionsResult {
    options: LookupOption[];
    loading: boolean;
    search: (keyword: string) => void;
}

/**
 * 指定仓库下的库位下拉选项（只取启用中的库位）。
 */
export function useLocationOptions(warehouseId?: number | null): UseLocationOptionsResult {
    const [options, setOptions] = useState<LookupOption[]>([]);
    const [loading, setLoading] = useState(false);
    const [keyword, setKeyword] = useState('');

    useEffect(() => {
        if (!warehouseId) {
            setOptions([]);
            return;
        }

        let cancelled = false;

        setLoading(true);

        locationApi
            .list({
                warehouse_id: warehouseId,
                q: keyword || undefined,
                is_active: 1,
                per_page: 100,
            })
            .then((result) => {
                if (!cancelled) {
                    setOptions(
                        result.data.map((location) => ({
                            label: location.code,
                            value: location.id,
                        })),
                    );
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setOptions([]);
                }
            })
            .finally(() => {
                if (!cancelled) {
                    setLoading(false);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [warehouseId, keyword]);

    const search = useCallback((value: string) => setKeyword(value), []);

    return { options, loading, search };
}
