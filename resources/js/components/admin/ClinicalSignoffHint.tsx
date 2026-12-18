import { Link } from '@inertiajs/react';
import { ShieldAlert } from 'lucide-react';
import { useI18n } from '@/lib/i18n';

export interface SignoffHint { unreviewed_ranges: number; unreviewed_templates: number; last_signed_at: string | null; last_signed_by: string | null; blocking: boolean }

/** Owner / pathologist hint on the dashboard: reference ranges and templates nobody has clinically reviewed yet. Hidden when everything is reviewed. */
export function ClinicalSignoffHint({ hint }: { hint: SignoffHint | null | undefined }) {
    const { t } = useI18n();
    const n = (hint?.unreviewed_ranges ?? 0) + (hint?.unreviewed_templates ?? 0);
    if (!hint || n <= 0) return null;
    return (
        <div role="status" data-testid="clinical-signoff-hint" className="flex flex-wrap items-center gap-3 rounded-2xl bg-warning-soft px-5 py-4 text-warning">
            <ShieldAlert className="size-5 shrink-0" aria-hidden />
            <div className="min-w-0 flex-1">
                <p className="text-[15px] font-semibold">{t('cso.dash', { n })}</p>
                <p className="text-[13px] text-ink-2">{t('cso.dashHint')} {hint.blocking ? t('cso.dashBlocking') : ''}</p>
            </div>
            <Link href="/settings/clinical-signoff" className="inline-flex h-10 items-center rounded-full bg-surface px-4 text-[14px] font-medium text-accent shadow-sm hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent" data-testid="clinical-signoff-link">{t('cso.dashOpen')}</Link>
        </div>
    );
}
