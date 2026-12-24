import { useCallback, useMemo, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { EMPTY_QUERY, type ListController, type ListQuery } from '@/components/datalist/types';

/** A DataList controller over any store: `commit` receives the whole next query. */
export function listController(query: ListQuery, loading: boolean, commit: (next: ListQuery) => void, reload: () => void): ListController {
    return {
        query,
        loading,
        reload,
        setFilters: (filters) => commit({ ...query, filters, page: 1 }),
        removeKeys: (keys) => commit({ ...query, filters: Object.fromEntries(Object.entries(query.filters).filter(([k]) => !keys.includes(k))), page: 1 }),
        clearFilters: () => commit({ ...query, filters: {}, page: 1 }),
        setSort: (sort) => commit({ ...query, sort, page: 1 }),
        setPage: (page) => commit({ ...query, page }),
        setPerPage: (perPage) => commit({ ...query, perPage, page: 1 }),
        apply: (q) => commit({ ...query, filters: q.filters, sort: q.sort, perPage: q.perPage, page: 1 }),
    };
}

/**
 * DataList state for an Inertia page whose endpoint takes plain parameters (`?status=ready&q=ali&page=2`) instead of Spatie `filter[...]`.
 * `keys` and `only` must be stable (module constants).
 */
export function useFlatList(keys: ReadonlyArray<string>, only?: string[]): ListController {
    const { url } = usePage();
    const [path = '', search = ''] = url.split('?');
    const [loading, setLoading] = useState(false);
    const query = useMemo<ListQuery>(() => {
        const sp = new URLSearchParams(search);
        const page = Number(sp.get('page'));
        const perPage = Number(sp.get('per_page'));
        return {
            ...EMPTY_QUERY,
            filters: Object.fromEntries(keys.map((k) => [k, sp.get(k) ?? ''] as const).filter(([, v]) => v !== '')),
            page: page > 0 ? page : 1,
            perPage: perPage > 0 ? perPage : null,
        };
    }, [search, keys]);
    const commit = useCallback(
        (next: ListQuery) => {
            const sp = new URLSearchParams(Object.entries(next.filters).filter(([, v]) => v !== ''));
            if (next.perPage) sp.set('per_page', String(next.perPage));
            if (next.page > 1) sp.set('page', String(next.page));
            const qs = sp.toString();
            router.get(`${path}${qs ? `?${qs}` : ''}`, {}, { preserveState: true, preserveScroll: true, replace: true, only, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
        },
        [path, only],
    );
    const reload = useCallback(() => commit(query), [commit, query]);
    return useMemo(() => listController(query, loading, commit, reload), [query, loading, commit, reload]);
}

/** DataList state for a short list the page already holds in full: the page filters its own rows with `list.query.filters`. */
export function useLocalList(): ListController {
    const [query, setQuery] = useState<ListQuery>(EMPTY_QUERY);
    const reload = useCallback(() => router.reload(), []);
    return useMemo(() => listController(query, false, setQuery, reload), [query, reload]);
}
