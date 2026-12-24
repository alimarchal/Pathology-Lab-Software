import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronDown, CircleCheck } from 'lucide-react';
import { formatCount } from '@/components/dashboard/format';
import type { DashboardStats, RangeCoverage, SignoffHint, TileKey } from '@/components/dashboard/types';
import { Card } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

interface Row {
    key: string;
    label: string;
    value: number;
    href: string | null;
    title?: string;
    testId?: string;
}

const SHOWN = 7;
const URGENT: Partial<Record<TileKey, string>> = { critical_calls: 'text-danger', overdue: 'text-warning', qc_attention: 'text-warning' };

/**
 * What waits, one line each: the stages of the work, then what else is not zero, then unfinished set-up (behind "n more" when the list is long).
 * The server sends each entry only to people who can act on it.
 */
export function Attention({ work, attention, missingPrices, ranges, signoff }: Pick<DashboardStats, 'work' | 'attention'> & { missingPrices?: number | null; ranges?: RangeCoverage | null; signoff?: SignoffHint | null }) {
    const { t } = useI18n();
    const [all, setAll] = useState(false);

    const rows: Row[] = [...work, ...attention].map((x) => ({ key: x.key, label: t(`dash.t.${x.key}`), value: Number(x.value), href: x.href }));
    if (missingPrices) rows.push({ key: 'prices', label: t('dash.a.prices'), value: missingPrices, title: t('dash.a.pricesWhy'), href: '/catalog/missing-prices', testId: 'missing-prices-hint' });
    const unreviewed = (signoff?.unreviewed_ranges ?? 0) + (signoff?.unreviewed_templates ?? 0);
    if (unreviewed > 0) rows.push({ key: 'signoff', label: t(signoff?.blocking ? 'dash.a.signoffBlocking' : 'dash.a.signoff'), value: unreviewed, title: t('dash.a.signoffWhy'), href: '/settings/clinical-signoff', testId: 'clinical-signoff-hint' });
    if (ranges && ranges.needed > 0) rows.push({ key: 'ranges', label: t('dash.a.ranges'), value: ranges.needed, title: t('dash.a.rangesWhy'), href: '/catalog/ranges/import', testId: 'range-coverage-hint' });

    const shown = all ? rows : rows.slice(0, SHOWN);
    return (
        <Card className="flex min-w-0 flex-col pb-2" data-testid="dash-attention">
            <h3 className="px-5 pt-5 pb-2 text-[15px] font-semibold text-ink">{t('dash.attention')}</h3>
            {rows.every((r) => r.value === 0) ? (
                <p className="flex flex-1 items-center justify-center gap-2 px-5 pt-6 pb-10 text-[14px] text-ink-3"><CircleCheck className="size-5 text-success" aria-hidden />{t('dash.waitEmpty')}</p>
            ) : (
                <ul id="dash-work">
                    {shown.map((r) => (
                        <li key={r.key} className="border-t border-line first:border-t-0"><WorkRow row={r} /></li>
                    ))}
                </ul>
            )}
            {rows.length > SHOWN && rows.some((r) => r.value > 0) ? (
                <button type="button" aria-expanded={all} aria-controls="dash-work" onClick={() => setAll(!all)} className="mx-3 mt-1 flex h-9 items-center gap-1.5 self-start rounded-lg px-2 text-[13px] font-medium text-accent hover:bg-hover">
                    {all ? t('dash.less') : t('dash.more', { n: rows.length - SHOWN })}
                    <ChevronDown className={cn('size-4 transition', all && 'rotate-180')} aria-hidden />
                </button>
            ) : null}
        </Card>
    );
}

function WorkRow({ row }: { row: Row }) {
    const body = (
        <>
            <span className={cn('min-w-0 truncate', row.value > 0 ? 'text-ink' : 'text-ink-3')}>{row.label}</span>
            <span className={cn('shrink-0 font-semibold tabular-nums', row.value > 0 ? (URGENT[row.key as TileKey] ?? 'text-ink') : 'font-normal text-ink-3')}>{formatCount(row.value)}</span>
        </>
    );
    const cls = 'flex min-h-10 items-center justify-between gap-3 px-5 py-2 text-[14px]';
    return row.href ? <Link href={row.href} title={row.title} data-testid={row.testId} className={cn(cls, 'transition hover:bg-hover focus-visible:bg-hover')}>{body}</Link> : <div className={cls}>{body}</div>;
}
