import { Link } from '@inertiajs/react';
import { CalendarDays, ListChecks, Route as RouteIcon } from 'lucide-react';
import { Badge } from '@/components/ui';
import { aptStatus, statusTone } from '@/lib/appointments';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';
import type { AptStatus } from '@/types/appointments';

export function AptStatusBadge({ status }: { status: AptStatus }) {
    return <Badge tone={statusTone(status)} dot>{aptStatus(status)}</Badge>;
}

/** The three views of the same bookings: day calendar, list, phlebotomist route sheet. */
export function AptTabs({ current }: { current: 'calendar' | 'list' | 'route' }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const items = [
        { key: 'calendar', href: '/appointments/calendar', label: t('apt.tab.calendar'), icon: CalendarDays },
        { key: 'list', href: '/appointments', label: t('apt.tab.list'), icon: ListChecks },
        ...(can('appointments.view') ? [{ key: 'route', href: '/appointments/route-sheet', label: t('apt.tab.route'), icon: RouteIcon }] : []),
    ] as const;
    return (
        <nav aria-label={t('apt.tab.label')} className="no-print mb-5 inline-flex max-w-full gap-0.5 overflow-x-auto rounded-[10px] bg-active p-0.5">
            {items.map((i) => (
                <Link
                    key={i.key}
                    href={i.href}
                    aria-current={i.key === current ? 'page' : undefined}
                    className={cn('inline-flex h-8 items-center gap-1.5 rounded-lg px-3 text-[13px] font-medium whitespace-nowrap transition', i.key === current ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}
                >
                    <i.icon className="size-4" aria-hidden />
                    {i.label}
                </Link>
            ))}
        </nav>
    );
}
