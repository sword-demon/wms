import { useMemo } from 'react';
import { partnerApi } from '../api/endpoints';
import { useRemoteOptions } from './useRemoteOptions';
import type { LookupOption } from './useRemoteOptions';

/**
 * 往来单位下拉选项。
 */
export function usePartnerOptions(): LookupOption[] {
    const remote = useRemoteOptions(
        (params) => partnerApi.list(params),
        (row) => ({ label: `${row.code} ${row.name}`, value: row.id }),
    );

    return useMemo(() => remote.options, [remote.options]);
}
