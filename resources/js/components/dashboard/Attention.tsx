import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import { formatCount } from '@/components/dashboard/format';
import type { RangeCoverage, SignoffHint, Tile } from '@/components/dashboard/types';
import { useI18n } from '@/lib/i18n';

interface Item {
    key: string;
    label: string;
    href: string | null;
    title?: string;
    testId?: string;
}

const SHOWN = 6;

/** One quiet line: what is not zero and not already a tile, then unfinished set-up. The server sends each entry only to people who can act on it. */
export function Attention({ tiles, missingPrices, ranges, signoff }: { tiles: Tile[]; missingPrices?: number | null; ranges?: RangeCoverage | null; signoff?: SignoffHint | null }) {
    const { t } = useI18n();
    const [all, setAll] = useState(false);

    const items: Item[] = tiles.map((x) => ({ key: x.key, label: t('dash.a', { label: t(`dash.t.${x.key}`), n: formatCount(Number(x.value)) }), href: x.href }));
    if (missingPrices) items.push({ key: 'prices', label: t('dash.a.prices', { n: formatCount(missingPrices) }), title: t('dash.a.pricesWhy'), href: '/catalog/missing-prices', testId: 'missing-prices-hint' });
    const unreviewed = (signoff?.unreviewed_ranges ?? 0) + (signoff?.unreviewed_templates ?? 0);
    if (unreviewed > 0) items.push({ key: 'signoff', label: t(signoff?.blocking ? 'dash.a.signoffBlocking' : 'dash.a.signoff', { n: formatCount(unreviewed) }), title: t('dash.a.signoffWhy'), href: '/settings/clinical-signoff', testId: 'clinical-signoff-hint' });
    if (ranges && ranges.needed > 0) items.push({ key: 'ranges', label: t('dash.a.ranges', { n: formatCount(ranges.needed) }), title: t('dash.a.rangesWhy'), href: '/catalog/ranges/import', testId: 'range-coverage-hint' });
    if (items.length === 0) return null;

    const shown = all ? items : items.slice(0, SHOWN);
    return (
        <section aria-labelledby="dash-attn" className="flex flex-wrap items-center gap-x-4 gap-y-1.5 px-1 text-[13px]" data-testid="dash-attention">
            <h2 id="dash-attn" className="flex items-center gap-2 font-semibold text-ink-2"><CircleAlert className="size-4 shrink-0 text-warning" aria-hidden />{t('dash.attention')}</h2>
            <ul role="list" className="contents">
                {shown.map((i) => (
                    <li key={i.key}>
                        {i.href ? <Link href={i.href} title={i.title} data-testid={i.testId} className="text-ink-2 underline decoration-[var(--border-strong)] underline-offset-4 hover:text-accent">{i.label}</Link> : <span className="text-ink-2">{i.label}</span>}
                    </li>
                ))}
                {items.length > shown.length ? (
                    <li><button type="button" onClick={() => setAll(true)} className="font-medium text-accent hover:underline">{t('dash.more', { n: items.length - shown.length })}</button></li>
                ) : null}
            </ul>
        </section>
    );
}
