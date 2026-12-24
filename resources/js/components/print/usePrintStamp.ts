import { usePage } from '@inertiajs/react';
import { useI18n } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

export interface PrintStamp {
    lab: string;
    branch: string;
    user: string;
    /** "20 Dec 2026, 09:14 AM" in the company timezone. */
    when: string;
    /** "Mon, 20 Dec 2026" in the company timezone. */
    dateLine: string;
    /** Localised "Printed on {when} by {user}". */
    footer: string;
}

/** Everything the print chrome needs, from shared props (company / branch / user) with the time rendered in the LAB timezone. */
export function usePrintStamp(): PrintStamp {
    const { t, locale } = useI18n();
    const auth = usePage<SharedProps>().props.auth;
    const tz = auth?.company?.timezone || undefined;
    const now = new Date();
    const loc = locale === 'ur' ? 'ur-PK-u-nu-latn' : 'en-GB';
    const fmt = (o: Intl.DateTimeFormatOptions): string => {
        try {
            return new Intl.DateTimeFormat(loc, { ...o, timeZone: tz }).format(now);
        } catch {
            return new Intl.DateTimeFormat(loc, o).format(now);
        }
    };
    const when = fmt({ day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true });
    const user = auth?.user.name ?? '';
    return {
        lab: auth?.company?.name ?? '',
        branch: auth?.branch.current?.name ?? '',
        user,
        when,
        dateLine: fmt({ weekday: 'short', day: '2-digit', month: 'short', year: 'numeric' }),
        footer: t('print.printedBy', { when, user }),
    };
}
