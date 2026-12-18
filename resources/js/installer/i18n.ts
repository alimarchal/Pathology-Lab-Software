import { useCallback, useSyncExternalStore } from 'react';
import { setUrduFont } from '@/lib/urduFont';
import { en, type Key } from './strings.en';
import { ur } from './strings.ur';

export type Locale = 'en' | 'ur';
let current: Locale = 'en';
const listeners = new Set<() => void>();

export function applyLocale(locale: Locale): void {
    current = locale;
    document.documentElement.lang = locale;
    document.documentElement.dir = locale === 'ur' ? 'rtl' : 'ltr';
    if (locale === 'ur') setUrduFont('nastaliq', true);
    listeners.forEach((l) => l());
}

export function t(key: Key, vars?: Record<string, string | number>): string {
    const raw = (current === 'ur' ? ur[key] : en[key]) || en[key];
    return vars ? raw.replace(/\{(\w+)\}/g, (_, k: string) => String(vars[k] ?? `{${k}}`)) : raw;
}

export function useT(): { t: typeof t; locale: Locale; dir: 'ltr' | 'rtl' } {
    const locale = useSyncExternalStore(
        (cb) => {
            listeners.add(cb);
            return () => listeners.delete(cb);
        },
        () => current,
        () => 'en' as Locale,
    );
    // eslint-disable-next-line react-hooks/exhaustive-deps
    const bound = useCallback((key: Key, vars?: Record<string, string | number>) => t(key, vars), [locale]);
    return { t: bound, locale, dir: locale === 'ur' ? 'rtl' : 'ltr' };
}
