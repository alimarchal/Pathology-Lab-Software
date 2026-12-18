import { Link } from '@inertiajs/react';
import { Tag } from 'lucide-react';
import { useI18n } from '@/lib/i18n';

/** Owner / manager hint on the dashboard: how many active tests have no price yet, one click to the fix-it screen. Hidden at zero. */
export function MissingPricesHint({ count }: { count: number | null | undefined }) {
    const { t } = useI18n();
    if (!count || count <= 0) return null;
    return (
        <div role="status" data-testid="missing-prices-hint" className="flex flex-wrap items-center gap-3 rounded-2xl bg-warning-soft px-5 py-4 text-warning">
            <Tag className="size-5 shrink-0" aria-hidden />
            <div className="min-w-0 flex-1">
                <p className="text-[15px] font-semibold">{t('qa.dash.missing', { n: count })}</p>
                <p className="text-[13px] text-ink-2">{t('qa.dash.missingHint')}</p>
            </div>
            <Link href="/catalog/missing-prices" className="inline-flex h-10 items-center rounded-full bg-surface px-4 text-[14px] font-medium text-accent shadow-sm hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent" data-testid="missing-prices-link">{t('qa.dash.fix')}</Link>
        </div>
    );
}
