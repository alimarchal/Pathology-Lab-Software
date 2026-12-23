import { useMemo } from 'react';
import type { ListController } from '@/components/datalist';

/**
 * Filters that belong to the screen itself (the approval stage, "tubes to collect"): always sent, never shown as a removable chip,
 * and kept when the person presses "Clear all" or opens a saved view.
 */
export function useFixedFilters<L extends ListController>(list: L, fixed: Record<string, string>): L {
    const sig = JSON.stringify(fixed);
    return useMemo(() => {
        const keep = JSON.parse(sig) as Record<string, string>;
        const filters = Object.fromEntries(Object.entries(list.query.filters).filter(([k]) => !(k in keep)));
        return {
            ...list,
            query: { ...list.query, filters },
            setFilters: (f: Record<string, string>) => list.setFilters({ ...f, ...keep }),
            clearFilters: () => list.setFilters(keep),
            apply: (q: Parameters<ListController['apply']>[0]) => list.apply({ ...q, filters: { ...q.filters, ...keep } }),
        };
    }, [list, sig]);
}
