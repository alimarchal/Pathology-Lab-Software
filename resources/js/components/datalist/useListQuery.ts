import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { api, HttpError } from '@/lib/http';
import type { PageMeta } from '@/types/shared';
import { buildQueryString, parseQuery } from '@/components/datalist/queryString';
import type { ListController, ListQuery } from '@/components/datalist/types';

interface Defaults {
    sort?: string | null;
    perPage?: number | null;
}

function controller(query: ListQuery, loading: boolean, commit: (next: ListQuery) => void, reload: () => void): ListController {
    return {
        query,
        loading,
        reload,
        setFilters: (filters) => commit({ ...query, filters, page: 1 }),
        removeKeys: (keys) => {
            const filters = { ...query.filters };
            keys.forEach((k) => delete filters[k]);
            commit({ ...query, filters, page: 1 });
        },
        clearFilters: () => commit({ ...query, filters: {}, page: 1 }),
        setSort: (sort) => commit({ ...query, sort, page: 1 }),
        setPage: (page) => commit({ ...query, page }),
        setPerPage: (perPage) => commit({ ...query, perPage, page: 1 }),
        apply: (q) => commit({ ...query, filters: q.filters, sort: q.sort, perPage: q.perPage, page: 1 }),
    };
}

/**
 * List state for an INERTIA page: the URL (`?filter[x]=..&sort=..&page=..`) is the single source of truth and every change is a
 * partial `router.get` (state/scroll preserved). The page reads rows from its own props.
 *
 *   const list = useInertiaList({ only: ['orders'], defaults: { sort: '-ordered_at' } });
 */
export function useInertiaList(opts: { only?: string[]; defaults?: Defaults } = {}): ListController {
    const { url } = usePage();
    const [path, search = ''] = url.split('?');
    const query = useMemo(() => parseQuery(search, opts.defaults), [search, opts.defaults]);
    const [loading, setLoading] = useState(false);

    const commit = useCallback(
        (next: ListQuery) => {
            const qs = buildQueryString(next);
            router.get(`${path}${qs ? `?${qs}` : ''}`, {}, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: opts.only,
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            });
        },
        [path, opts.only],
    );
    const reload = useCallback(() => commit(query), [commit, query]);
    return useMemo(() => controller(query, loading, commit, reload), [query, loading, commit, reload]);
}

export interface FetchList<T> extends ListController {
    rows: T[];
    meta: PageMeta | null;
    error: HttpError | null;
}

/**
 * List state for a JSON endpoint (modals, dashboards, embedded lists, or pages that are not Inertia-driven). Same URL contract and
 * the same `ListController`; the hook also fetches `{ data, meta }` / paginator JSON from `endpoint`.
 *
 *   const list = useFetchList<Patient>('/lab/patients', { dataKey: 'data' });
 */
export function useFetchList<T>(
    endpoint: string,
    opts: {
        defaults?: Defaults;
        syncUrl?: boolean;
        initialQuery?: ListQuery;
        dataKey?: string;
        /** Replace the HTTP call (demos, tests, client-side data). Receives the query string without `?`. */
        fetcher?: (queryString: string, signal: AbortSignal) => Promise<Record<string, unknown>>;
    } = {},
): FetchList<T> {
    const { syncUrl = true, dataKey, fetcher } = opts;
    const [query, setQuery] = useState<ListQuery>(() => opts.initialQuery ?? (syncUrl ? parseQuery(window.location.search, opts.defaults) : parseQuery('', opts.defaults)));
    const [rows, setRows] = useState<T[]>([]);
    const [meta, setMeta] = useState<PageMeta | null>(null);
    const [error, setError] = useState<HttpError | null>(null);
    const [loading, setLoading] = useState(true);
    const [tick, setTick] = useState(0);
    const abort = useRef<AbortController | null>(null);

    const commit = useCallback(
        (next: ListQuery) => {
            setQuery(next);
            if (syncUrl) {
                const qs = buildQueryString(next);
                window.history.replaceState(window.history.state, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`);
            }
        },
        [syncUrl],
    );

    useEffect(() => {
        if (!syncUrl) return;
        const onPop = () => setQuery(parseQuery(window.location.search, opts.defaults));
        window.addEventListener('popstate', onPop);
        return () => window.removeEventListener('popstate', onPop);
    }, [syncUrl, opts.defaults]);

    const qs = useMemo(() => buildQueryString(query), [query]);

    useEffect(() => {
        abort.current?.abort();
        const ac = new AbortController();
        abort.current = ac;
        setLoading(true);
        (fetcher ? fetcher(qs, ac.signal) : api.get<Record<string, unknown>>(`${endpoint}${qs ? `?${qs}` : ''}`, undefined, ac.signal))
            .then((res) => {
                const body = (dataKey ? (res[dataKey] as Record<string, unknown>) : res) as { data?: T[] } & Partial<PageMeta> & { meta?: PageMeta };
                setRows(body.data ?? []);
                setMeta(body.meta ?? (body.current_page !== undefined ? (body as PageMeta) : null));
                setError(null);
                setLoading(false);
            })
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(e instanceof HttpError ? e : new HttpError(0, e instanceof Error ? e.message : 'Network error'));
                setLoading(false);
            });
        return () => ac.abort();
    }, [endpoint, qs, tick, dataKey, fetcher]);

    const reload = useCallback(() => setTick((n) => n + 1), []);
    const base = useMemo(() => controller(query, loading, commit, reload), [query, loading, commit, reload]);
    return useMemo(() => ({ ...base, rows, meta, error }), [base, rows, meta, error]);
}
