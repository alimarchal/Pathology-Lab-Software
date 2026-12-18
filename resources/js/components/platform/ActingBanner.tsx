import { router, usePage } from '@inertiajs/react';
import { useI18n } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

/** Shown to a platform admin who entered a company: who they act as and a one-click way back to the console (the exit is audited). */
export function ActingBanner() {
    const { props } = usePage<SharedProps>();
    const { t } = useI18n();
    if (!props.auth?.acting_company) return null;
    return (
        <div role="status" data-testid="acting-banner" className="no-print flex flex-wrap items-center gap-3 bg-warning-soft px-4 py-2 text-[13px] text-warning sm:px-6 lg:px-8">
            <span className="font-medium">{t('qa.pf.acting', { name: props.auth.company?.name ?? '' })}</span>
            <button type="button" onClick={() => router.delete('/platform/acting-company')} className="rounded-full bg-surface px-3 py-1 text-[13px] font-medium text-accent shadow-sm hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent" data-testid="acting-leave">{t('qa.pf.leave')}</button>
        </div>
    );
}
