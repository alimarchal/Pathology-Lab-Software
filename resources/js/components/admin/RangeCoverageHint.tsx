import { Link } from '@inertiajs/react';
import { ListChecks } from 'lucide-react';
import { useI18n } from '@/lib/i18n';

interface Coverage { parameters: number; with_range: number; needed: number; percent: number }

/** Owner / manager hint on the dashboard: how many numeric parameters still have no sourced reference range. Hidden when nothing is missing. */
export function RangeCoverageHint({ coverage }: { coverage: Coverage | null | undefined }) {
    const { t } = useI18n();
    if (!coverage || coverage.needed <= 0) return null;
    return (
        <div role="status" data-testid="range-coverage-hint" className="flex flex-wrap items-center gap-3 rounded-2xl bg-warning-soft px-5 py-4 text-warning">
            <ListChecks className="size-5 shrink-0" aria-hidden />
            <div className="min-w-0 flex-1">
                <p className="text-[15px] font-semibold">{t('rng.dash', { with: coverage.with_range, total: coverage.parameters, pct: coverage.percent })}</p>
                <p className="text-[13px] text-ink-2">{t('rng.dashHint', { n: coverage.needed })}</p>
            </div>
            <Link href="/catalog/ranges/import" className="inline-flex h-10 items-center rounded-full bg-surface px-4 text-[14px] font-medium text-accent shadow-sm hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent" data-testid="range-coverage-link">{t('rng.dashFix')}</Link>
        </div>
    );
}
