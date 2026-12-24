import { useMemo, useState } from 'react';
import type { ListController, ListQuery } from '@/components/datalist';
import { buildQueryString, parseQuery } from '@/components/datalist';

interface Options<T> {
    sort: string;
    /** Does the row pass the active filters? */
    match: (row: T, filters: Record<string, string>) => boolean;
    /** Sort name => value of the row. */
    sorters: Record<string, (row: T) => string | number>;
}

/** A DataList over rows that are already on the page (roles, branches): search, filter and sort happen here; the URL keeps the state. */
export function useLocalList<T>(all: ReadonlyArray<T>, { sort, match, sorters }: Options<T>): { list: ListController; rows: T[] } {
    const [query, setQuery] = useState<ListQuery>(() => parseQuery(window.location.search, { sort }));
    const list = useMemo<ListController>(() => {
        const commit = (next: ListQuery) => {
            setQuery(next);
            const qs = buildQueryString({ ...next, sort: next.sort === sort ? null : next.sort });
            window.history.replaceState(window.history.state, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`);
        };
        const filters = (f: Record<string, string>) => commit({ ...query, filters: f });
        return {
            query,
            loading: false,
            setFilters: filters,
            removeKeys: (keys) => filters(Object.fromEntries(Object.entries(query.filters).filter(([k]) => !keys.includes(k)))),
            clearFilters: () => filters({}),
            setSort: (s) => commit({ ...query, sort: s }),
            setPage: () => undefined,
            setPerPage: () => undefined,
            apply: (q) => commit({ ...query, filters: q.filters, sort: q.sort }),
            reload: () => undefined,
        };
    }, [query, sort]);

    const by = query.sort ? sorters[query.sort.replace(/^-/, '')] : undefined;
    const rows = all.filter((r) => match(r, query.filters));
    if (by) {
        const dir = query.sort?.startsWith('-') ? -1 : 1;
        rows.sort((a, b) => {
            const [x, y] = [by(a), by(b)];
            return dir * (typeof x === 'number' && typeof y === 'number' ? x - y : String(x).localeCompare(String(y)));
        });
    }
    return { list, rows };
}
