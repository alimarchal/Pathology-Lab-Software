import { useCallback, useSyncExternalStore } from 'react';
import { en, type MessageKey } from '@/lib/i18n/en';
import { ur } from '@/lib/i18n/ur';
import { currentUrduFont, setUrduFont } from '@/lib/urduFont';

export type Locale = 'en' | 'ur';
export type { MessageKey };
type Vars = Record<string, string | number>;

const dictionaries: Record<Locale, Record<MessageKey, string>> = { en, ur };
export const RTL_LOCALES: ReadonlyArray<Locale> = ['ur'];

function initial(): Locale {
    try {
        const stored = localStorage.getItem('locale');
        if (stored === 'ur' || stored === 'en') return stored;
    } catch {
        /* storage unavailable */
    }
    return 'en';
}

let current: Locale = initial();
const listeners = new Set<() => void>();

function applyToDocument(locale: Locale): void {
    document.documentElement.lang = locale;
    document.documentElement.dir = RTL_LOCALES.includes(locale) ? 'rtl' : 'ltr';
    setUrduFont(currentUrduFont(), locale === 'ur'); // the Urdu font file is fetched only while Urdu is on
}
applyToDocument(current);

export function getLocale(): Locale {
    return current;
}

export function setLocale(locale: Locale): void {
    current = locale;
    try {
        localStorage.setItem('locale', locale);
    } catch {
        /* storage unavailable */
    }
    applyToDocument(locale);
    listeners.forEach((l) => l());
    window.dispatchEvent(new CustomEvent('lab:locale', { detail: locale }));
}

/** Translate a key. Falls back to English, then to the key. `{name}` placeholders are replaced from `vars`. */
export function t(key: MessageKey, vars?: Vars): string {
    const raw = dictionaries[current][key] || en[key] || key;
    return vars ? raw.replace(/\{(\w+)\}/g, (_, k: string) => String(vars[k] ?? `{${k}}`)) : raw;
}

/** Hook: re-renders on locale change. Use `const { t, locale, dir } = useI18n()` in components. */
export function useI18n(): { t: typeof t; locale: Locale; dir: 'ltr' | 'rtl'; setLocale: (l: Locale) => void } {
    const locale = useSyncExternalStore(
        (cb) => {
            listeners.add(cb);
            return () => listeners.delete(cb);
        },
        () => current,
        () => 'en' as Locale,
    );
    // `t` reads module state; identity changes with the locale so memoised children refresh.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    const bound = useCallback((key: MessageKey, vars?: Vars) => t(key, vars), [locale]);
    return { t: bound, locale, dir: RTL_LOCALES.includes(locale) ? 'rtl' : 'ltr', setLocale };
}
