import { useCallback, useMemo, useState } from 'react';

/** Page state kept in the query string (shareable, survives reload). Values equal to their default are left out of the URL. */
export function useUrlState<K extends string>(defaults: Record<K, string>): { values: Record<K, string>; set: (patch: Partial<Record<K, string>>) => void; reset: (keys?: K[]) => void } {
    const base = useMemo(() => defaults, []); // eslint-disable-line react-hooks/exhaustive-deps
    const read = useCallback((): Record<K, string> => {
        const sp = new URLSearchParams(window.location.search);
        const out = { ...base };
        for (const k of Object.keys(base) as K[]) {
            const v = sp.get(k);
            if (v !== null) out[k] = v;
        }
        return out;
    }, [base]);
    const [values, setValues] = useState<Record<K, string>>(read);

    const write = useCallback(
        (next: Record<K, string>): void => {
            const sp = new URLSearchParams(window.location.search);
            for (const k of Object.keys(base) as K[]) {
                if (next[k] === '' || next[k] === base[k]) sp.delete(k);
                else sp.set(k, next[k]);
            }
            const qs = sp.toString();
            window.history.replaceState(window.history.state, '', `${window.location.pathname}${qs ? `?${qs}` : ''}`);
        },
        [base],
    );

    const set = useCallback(
        (patch: Partial<Record<K, string>>): void => {
            setValues((cur) => {
                const next = { ...cur, ...patch } as Record<K, string>;
                write(next);
                return next;
            });
        },
        [write],
    );

    const reset = useCallback(
        (keys?: K[]): void => {
            setValues((cur) => {
                const next = { ...cur };
                for (const k of keys ?? (Object.keys(base) as K[])) next[k] = base[k];
                write(next);
                return next;
            });
        },
        [base, write],
    );

    return { values, set, reset };
}

/** Local YYYY-MM-DD. */
export function isoDay(d: Date): string {
    const p = (n: number): string => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
}

export type DatePreset = 'today' | 'yesterday' | 'last_7' | 'last_30' | 'this_month' | 'last_month' | 'this_quarter' | 'this_year';

export const DATE_PRESETS: ReadonlyArray<DatePreset> = ['today', 'yesterday', 'last_7', 'last_30', 'this_month', 'last_month', 'this_quarter', 'this_year'];

export function presetDates(p: DatePreset, now = new Date()): { from: string; to: string } {
    const day = (d: Date): string => isoDay(d);
    const y = now.getFullYear();
    const m = now.getMonth();
    switch (p) {
        case 'today':
            return { from: day(now), to: day(now) };
        case 'yesterday': {
            const d = new Date(y, m, now.getDate() - 1);
            return { from: day(d), to: day(d) };
        }
        case 'last_7':
            return { from: day(new Date(y, m, now.getDate() - 6)), to: day(now) };
        case 'last_30':
            return { from: day(new Date(y, m, now.getDate() - 29)), to: day(now) };
        case 'this_month':
            return { from: day(new Date(y, m, 1)), to: day(now) };
        case 'last_month':
            return { from: day(new Date(y, m - 1, 1)), to: day(new Date(y, m, 0)) };
        case 'this_quarter':
            return { from: day(new Date(y, Math.floor(m / 3) * 3, 1)), to: day(now) };
        case 'this_year':
            return { from: day(new Date(y, 0, 1)), to: day(now) };
    }
}

export function matchPreset(from: string, to: string): DatePreset | null {
    return DATE_PRESETS.find((p) => {
        const r = presetDates(p);
        return r.from === from && r.to === to;
    }) ?? null;
}
