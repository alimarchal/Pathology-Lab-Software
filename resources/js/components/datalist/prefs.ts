import { useCallback, useState } from 'react';
import { readJson, writeJson } from '@/lib/storage';
import type { DataListColumn } from '@/components/datalist/types';

export type Density = 'comfortable' | 'compact';

export function useDensity(): [Density, (d: Density) => void] {
    const [density, set] = useState<Density>(() => readJson<Density>('lab.density', 'comfortable'));
    return [
        density,
        useCallback((d: Density) => {
            set(d);
            writeJson('lab.density', d);
        }, []),
    ];
}

/** Hidden column keys per list, persisted per browser. Columns marked `defaultHidden` start hidden; `required` never hides. */
export function useColumnPrefs<T>(listId: string, columns: ReadonlyArray<DataListColumn<T>>): {
    visible: ReadonlyArray<DataListColumn<T>>;
    hidden: ReadonlySet<string>;
    toggle: (key: string) => void;
    reset: () => void;
} {
    const storeKey = `lab.cols.${listId}`;
    const defaults = columns.filter((c) => c.defaultHidden).map((c) => c.key);
    const [hiddenKeys, setHiddenKeys] = useState<string[]>(() => readJson<string[]>(storeKey, defaults));
    const hidden = new Set(hiddenKeys.filter((k) => !columns.find((c) => c.key === k)?.required));
    const persist = (next: string[]) => {
        setHiddenKeys(next);
        writeJson(storeKey, next);
    };
    return {
        visible: columns.filter((c) => !hidden.has(c.key)),
        hidden,
        toggle: (key) => persist(hidden.has(key) ? [...hidden].filter((k) => k !== key) : [...hidden, key]),
        reset: () => persist(defaults),
    };
}

/** Async-select labels so chips and the print line can show "Dr. Khan" instead of a uuid after a reload. */
export function useLabelCache(listId: string): { get: (defKey: string, value: string) => string | undefined; put: (defKey: string, value: string, label: string) => void } {
    const key = `lab.labels.${listId}`;
    const [cache, setCache] = useState<Record<string, string>>(() => readJson<Record<string, string>>(key, {}));
    return {
        get: (defKey, value) => cache[`${defKey}:${value}`],
        put: (defKey, value, label) => {
            const next = { ...cache, [`${defKey}:${value}`]: label };
            setCache(next);
            writeJson(key, next);
        },
    };
}
