import { t } from '@/lib/i18n';

function unitOf(days: number): string {
    if (days > 0 && days % 365 === 0) return t('ad.age.yearsN', { n: days / 365 });
    if (days > 0 && days % 30 === 0) return t('ad.age.monthsN', { n: days / 30 });
    return t('ad.age.daysN', { n: days });
}

/** "0 – 1 y", "12 y and over" from day bounds. */
export function ageText(min: number, max: number | null): string {
    if (max === null) return min === 0 ? t('ad.age.all') : t('ad.age.from', { age: unitOf(min) });
    return `${min === 0 ? '0' : unitOf(min)} – ${unitOf(max)}`;
}

export function rangeText(r: { low: string | null; high: string | null; text_range: string | null }): string {
    if (r.low !== null && r.high !== null) return `${r.low} – ${r.high}`;
    if (r.low !== null) return `≥ ${r.low}`;
    if (r.high !== null) return `≤ ${r.high}`;
    return r.text_range ?? '';
}
