import type { ReactNode } from 'react';
import { UserRound } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { ageLabel } from '@/lib/counter';

interface Props {
    name: string;
    mrn: string | null | undefined;
    /** ISO date (YYYY-MM-DD). With the MRN it is the second identifier (ISO 15189: two identifiers on every lab screen). */
    dob: string | null | undefined;
    sex?: string | null;
    /** Already formatted age, used only when there is no date of birth. */
    age?: string | null;
    note?: string | null;
    children?: ReactNode;
}

/**
 * The patient strip every lab screen shows (result sheet, narrative report, order): full name + MRN + date of birth, so the person at the bench
 * can match the screen to the tube label with two identifiers. Same words and order everywhere.
 */
export function PatientBanner({ name, mrn, dob, sex, age, note, children }: Props) {
    const { t } = useI18n();
    const sexKey = sex === 'male' || sex === 'female' ? sex : sex ? 'other' : null;
    return (
        <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-1" role="group" aria-label={t('ux.banner.label')} data-testid="patient-banner" title={t('ux.banner.check')}>
            <span className="grid size-9 shrink-0 place-items-center rounded-full bg-accent-soft text-accent" aria-hidden><UserRound className="size-[18px]" /></span>
            <span className="min-w-0 truncate text-[17px] font-semibold text-ink" data-testid="banner-name">{name}</span>
            <dl className="flex flex-wrap items-center gap-x-4 gap-y-0.5 text-[13px] text-ink-2">
                <div className="flex items-baseline gap-1.5" data-testid="banner-mrn"><dt className="text-ink-3">{t('ux.banner.mrn')}</dt><dd className="ltr-iso font-medium text-ink">{mrn ?? '-'}</dd></div>
                <div className="flex items-baseline gap-1.5" data-testid="banner-dob">
                    <dt className="text-ink-3">{t('ux.banner.dob')}</dt>
                    <dd className="font-medium text-ink"><span className="ltr-iso">{dob ? formatDate(dob) : '-'}</span>{dob ? <span className="text-ink-2"> ({ageLabel(dob)})</span> : age ? <span className="text-ink-2"> ({age})</span> : null}</dd>
                </div>
                {sexKey ? <div className="flex items-baseline gap-1.5"><dd>{t(`lab.sex.${sexKey}` as 'lab.sex.male')}</dd></div> : null}
            </dl>
            {children}
            {note ? <span className="text-[13px] text-warning">{note}</span> : null}
        </div>
    );
}
