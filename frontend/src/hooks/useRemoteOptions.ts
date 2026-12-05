import { useCallback, useEffect, useRef, useState } from 'react';
import type { PaginatedResult } from '../api/types';

export interface LookupOption {
    label: string;
    value: number;
}

export interface UseRemoteOptionsResult {
    options: LookupOption[];
    loading: boolean;
    /** 远程搜索关键字。 */
    search: (keyword: string) => void;
    /** 重新拉取选项。 */
    reload: () => void;
}

/**
 * 远程下拉选项：关键字变化时重新查询第一页。
 *
 * fetcher 与 toOption 用 ref 持有，调用方可以传内联函数而不会触发死循环。
 */
export function useRemoteOptions<T>(
    fetcher: (params: { q?: string; page: number; per_page: number }) => Promise<PaginatedResult<T>>,
    toOption: (row: T) => LookupOption,
): UseRemoteOptionsResult {
    const [options, setOptions] = useState<LookupOption[]>([]);
    const [loading, setLoading] = useState(false);
    const [keyword, setKeyword] = useState('');
    const [reloadToken, setReloadToken] = useState(0);

    const fetcherRef = useRef(fetcher);
    const toOptionRef = useRef(toOption);

    useEffect(() => {
        fetcherRef.current = fetcher;
        toOptionRef.current = toOption;
    }, [fetcher, toOption]);

    useEffect(() => {
        let cancelled = false;

        setLoading(true);

        fetcherRef
            .current({ q: keyword || undefined, page: 1, per_page: 100 })
            .then((result) => {
                if (!cancelled) {
                    setOptions(result.data.map((row) => toOptionRef.current(row)));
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
    }, [keyword, reloadToken]);

    const search = useCallback((value: string) => setKeyword(value), []);
    const reload = useCallback(() => setReloadToken((token) => token + 1), []);

    return { options, loading, search, reload };
}
