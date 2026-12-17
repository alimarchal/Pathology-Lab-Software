import { useCallback, useEffect, useState } from 'react';
import { endpointLoader, type AsyncLoader } from '@/components/form';
import { api } from '@/lib/http';

/** Back-office JSON API root (routes/admin.php). */
export const A = '/admin/api';

export interface Envelope<T> {
    message: string;
    data: T;
}

export interface LookupRow {
    id: string;
    name: string;
    code?: string | null;
}

const cache = new Map<string, Promise<LookupRow[]>>();

/** Small id/name lists for dropdowns (cached per page load; call `refresh` after creating a record). */
export function useLookup(name: string | null, params: Record<string, string> = {}): { rows: LookupRow[]; loading: boolean; refresh: () => void } {
    const [rows, setRows] = useState<LookupRow[]>([]);
    const [loading, setLoading] = useState(Boolean(name));
    const [tick, setTick] = useState(0);
    const qs = new URLSearchParams({ limit: '100', ...params }).toString();
    useEffect(() => {
        if (!name) return;
        const key = `${name}?${qs}`;
        if (tick > 0) cache.delete(key);
        let p = cache.get(key);
        if (!p) {
            p = api.get<{ data: LookupRow[] }>(`${A}/lookups/${name}?${qs}`).then((r) => r.data);
            cache.set(key, p);
        }
        let live = true;
        setLoading(true);
        p.then((r) => live && setRows(r)).catch(() => cache.delete(key)).finally(() => live && setLoading(false));
        return () => {
            live = false;
        };
    }, [name, qs, tick]);
    const refresh = useCallback(() => setTick((n) => n + 1), []);
    return { rows, loading, refresh };
}

/** "12.5000" -> "12.5", "3.000" -> "3" for display. */
export function trimNumber(v: string | number | null | undefined): string {
    if (v === null || v === undefined || v === '') return '';
    const n = Number(v);
    return Number.isFinite(n) ? String(Math.round(n * 10000) / 10000) : String(v);
}

/** Typeahead loaders over /admin/api/lookups (permission-gated server side). */
export const adminTestLoader: AsyncLoader = endpointLoader<LookupRow>(`${A}/lookups/tests`, (r) => ({ value: r.id, label: r.name, description: r.code ?? undefined }));
export const adminItemLoader: AsyncLoader = endpointLoader<LookupRow>(`${A}/lookups/items`, (r) => ({ value: r.id, label: r.name, description: r.code ?? undefined }));

/** LIS parameter search for analyzer mapping (/admin/api/instruments/parameter-search). */
export const endpointLoaderForParams: AsyncLoader = endpointLoader<{ id: string; name: string }>(`${A}/instruments/parameter-search`, (r) => ({ value: r.id, label: r.name }));
