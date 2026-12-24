import { useCallback } from 'react';
import { usePage } from '@inertiajs/react';
import { getLocale } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

const intl = (): string => (getLocale() === 'ur' ? 'ur-PK-u-nu-latn' : 'en-GB');
const day = (iso: string): Date => new Date(`${iso}T00:00:00`);

export const formatCount = (n: number): string => new Intl.NumberFormat(intl()).format(n);

/** Short amount for tiles and axes the Pakistani way: 12.5 L (lakh), 1.2 Cr (crore), 45,000 below one lakh. */
export function compactAmount(value: string | number): string {
    const n = Number(value);
    if (!Number.isFinite(n)) return '';
    const abs = Math.abs(n);
    const ur = getLocale() === 'ur';
    const one = (v: number) => formatCount(Math.round(v * 10) / 10);
    const text = abs >= 1e7 ? `${one(abs / 1e7)} ${ur ? 'کروڑ' : 'Cr'}` : abs >= 1e5 ? `${one(abs / 1e5)} ${ur ? 'لاکھ' : 'L'}` : formatCount(Math.round(abs));
    return n < 0 ? `-${text}` : text;
}

/** Keeps a number with its sign, unit or currency in one piece inside a right-to-left sentence. */
export const isolate = (text: string): string => `\u2068${text}\u2069`;

/** `compactAmount` in the company currency: `PKR 12.5 L`. With an Urdu unit the whole amount reads right to left (`PKR 12.5`, then the unit). */
export function useCompactMoney(): (v: string | number) => string {
    const currency = usePage<SharedProps>().props.auth?.company?.currency ?? 'PKR';
    return useCallback((v) => {
        const text = `${currency} ${compactAmount(v)}`;
        return /[\u0600-\u06FF]/.test(text) ? `\u2067${text}\u2069` : text;
    }, [currency]);
}

export const monthShort = (iso: string): string => new Intl.DateTimeFormat(intl(), { month: 'short' }).format(day(iso));
export const monthLong = (iso: string): string => new Intl.DateTimeFormat(intl(), { month: 'long', year: 'numeric' }).format(day(iso));
export const dayShort = (iso: string): string => new Intl.DateTimeFormat(intl(), { day: 'numeric', month: 'short' }).format(day(iso));
/** A moment without its year: `24 Dec, 23:14`. */
export const dayTime = (iso: string): string => new Intl.DateTimeFormat(intl(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
export const dayLong = (iso: string): string => new Intl.DateTimeFormat(intl(), { dateStyle: 'medium' }).format(day(iso));

/** A "nice" axis maximum (1, 2, 5 x 10^k) so ticks land on round numbers; at least `min` so counts never get half ticks. */
export function niceMax(max: number, min = 2): number {
    if (max <= min) return min;
    const exp = 10 ** Math.floor(Math.log10(max));
    const f = max / exp;
    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 4 ? 4 : f <= 6 ? 6 : 10) * exp;
}
