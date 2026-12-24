import { getLocale } from '@/lib/i18n';

export const intlLocale = (): string => (getLocale() === 'ur' ? 'ur-PK-u-nu-latn' : 'en-GB');

/** Money from a decimal string/number in the company currency, e.g. `PKR 1,250.00`. Amounts stay Latin digits for lab clarity. */
export function formatMoney(value: string | number | null | undefined, currency = 'PKR'): string {
    if (value === null || value === undefined || value === '') return '';
    const n = typeof value === 'number' ? value : Number(value);
    if (Number.isNaN(n)) return String(value);
    return `${currency} ${new Intl.NumberFormat(intlLocale(), { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n)}`;
}

export function formatDate(value: string | Date | null | undefined, withTime = false): string {
    if (!value) return '';
    const d = typeof value === 'string' ? new Date(value) : value;
    if (Number.isNaN(d.getTime())) return String(value);
    return new Intl.DateTimeFormat(intlLocale(), withTime ? { dateStyle: 'medium', timeStyle: 'short' } : { dateStyle: 'medium' }).format(d);
}

/** "5 min ago" style, via Intl.RelativeTimeFormat. */
export function relativeTime(value: string | Date): string {
    const d = typeof value === 'string' ? new Date(value) : value;
    const secs = Math.round((d.getTime() - Date.now()) / 1000);
    const rtf = new Intl.RelativeTimeFormat(intlLocale(), { numeric: 'auto' });
    const steps: Array<[Intl.RelativeTimeFormatUnit, number]> = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]];
    for (const [unit, size] of steps) if (Math.abs(secs) >= size) return rtf.format(Math.round(secs / size), unit);
    return rtf.format(secs, 'second');
}

/** Local ISO date (YYYY-MM-DD), the format Spatie date filters expect. */
export function isoDate(d: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}
