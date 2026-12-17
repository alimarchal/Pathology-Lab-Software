import { usePage } from '@inertiajs/react';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

interface Props {
    title: string;
    /** [label, value] pairs shown as "Filters: label: value; ...". */
    filters?: ReadonlyArray<{ label: string; value: string }>;
}

/** Print-only page header for any screen: lab, branch, title, filter summary line and generation stamp. Hidden on screen. */
export function PrintHeader({ title, filters = [] }: Props) {
    const { t } = useI18n();
    const auth = usePage<SharedProps>().props.auth;
    return (
        <div className="print-only print-head" data-testid="print-head">
            <h1>{title}</h1>
            <p>
                {[auth?.company?.name, auth?.branch.current?.name].filter(Boolean).join(' · ')}
                {auth ? ` — ${t('print.generated', { date: formatDate(new Date(), true), user: auth.user.name })}` : ''}
            </p>
            <p data-testid="print-filters">
                {t('print.filters')}: {filters.length ? filters.map((f) => `${f.label}: ${f.value}`).join('; ') : t('print.noFilters')}
            </p>
        </div>
    );
}
