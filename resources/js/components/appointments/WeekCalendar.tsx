import { useMemo } from 'react';
import { Plus } from 'lucide-react';
import { aptStatus, aptType, dayLabel, today } from '@/lib/appointments';
import { useViewport } from '@/hooks/useMediaQuery';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { AptType, CalendarBooking, CalendarColumn } from '@/types/appointments';

export interface WeekDay {
    date: string;
    columns: CalendarColumn[];
}

const ROW = 72; // px per hour
const LOOK: Partial<Record<AptType, string>> = {
    lab_visit: 'bg-accent-soft text-accent border-accent',
    home_collection: 'bg-success-soft text-success border-success',
    imaging: 'bg-info-soft text-info border-info',
    corporate: 'bg-warning-soft text-warning border-warning',
};
const look = (a: CalendarBooking) => (a.status === 'no_show' ? 'bg-danger-soft text-danger border-danger' : (LOOK[a.type] ?? 'bg-active text-ink-2 border-line-strong'));
const minutes = (hm: string) => Number(hm.slice(0, 2)) * 60 + Number(hm.slice(3, 5));
const hour = (h: number) => `${String(h).padStart(2, '0')}:00`;

/** Overlapping bookings share the width of the day in lanes. */
function lanes(items: CalendarBooking[], least: number): Array<{ a: CalendarBooking; lane: number; of: number }> {
    const out: Array<{ a: CalendarBooking; lane: number; of: number; end: number }> = [];
    let group: typeof out = [];
    let groupEnd = -1;
    const flush = () => {
        const of = Math.max(1, ...group.map((g) => g.lane + 1));
        out.push(...group.map((g) => ({ ...g, of })));
        group = [];
    };
    for (const a of [...items].sort((x, y) => x.start.localeCompare(y.start))) {
        const start = minutes(a.start);
        const end = Math.max(start + (least / ROW) * 60, minutes(a.end));
        if (group.length && start >= groupEnd) flush();
        const taken = new Set(group.filter((g) => g.end > start).map((g) => g.lane));
        let lane = 0;
        while (taken.has(lane)) lane++;
        group.push({ a, lane, of: 1, end });
        groupEnd = Math.max(groupEnd, end);
    }
    flush();
    return out;
}

interface Props {
    days: WeekDay[];
    onOpen: (id: string) => void;
    /** Free hour pressed: the first free start time in it. Absent when the user may not book. */
    onFree?: (date: string, start: string, resourceId?: string) => void;
}

/** One week as a time grid (the timetable of the IMS app); on phones a list of the days. */
export function WeekCalendar({ days, onOpen, onFree }: Props) {
    const { t, locale } = useI18n();
    const phone = useViewport() === 'phone';
    const least = locale === 'ur' ? 34 : 24; // smallest readable block; Nastaliq needs more height
    const now = today();
    const all = useMemo(() => days.map((d) => ({
        date: d.date,
        closed: d.columns.length > 0 && d.columns.every((c) => c.closed) ? (d.columns[0]?.closed ?? null) : null,
        bookings: d.columns.flatMap((c) => c.appointments).sort((a, b) => a.start.localeCompare(b.start)),
        free: d.columns.filter((c) => !c.closed).flatMap((c) => c.slots.filter((s) => !s.past && s.open > 0).map((s) => ({ start: s.start, resource: c.resource?.id }))).sort((a, b) => a.start.localeCompare(b.start)),
    })), [days]);

    const starts = days.flatMap((d) => d.columns.flatMap((c) => [...c.slots, ...c.appointments]));
    const from = starts.length ? Math.floor(Math.min(...starts.map((s) => minutes(s.start))) / 60) : 8;
    const to = starts.length ? Math.ceil(Math.max(...starts.map((s) => minutes(s.end))) / 60) : 20;
    const hours = Array.from({ length: Math.max(1, to - from) }, (_, i) => from + i);
    const weekday = (d: string) => new Intl.DateTimeFormat(locale === 'ur' ? 'ur-PK' : 'en-GB', { weekday: 'short' }).format(new Date(`${d}T00:00:00`));

    if (phone) {
        return (
            <div className="flex flex-col gap-3" data-testid="cal-week">
                {all.map((d) => (
                    <section key={d.date} className={cn('rounded-2xl bg-surface p-3 shadow-[var(--shadow-sm)]', d.date === now && 'ring-1 ring-accent')}>
                        <header className="mb-1 flex items-center justify-between gap-2">
                            <h3 className={cn('text-[14px] font-semibold', d.date === now ? 'text-accent' : 'text-ink')}>{dayLabel(d.date)}</h3>
                            {onFree && d.free[0] ? <button type="button" className="inline-flex h-9 items-center gap-1 px-1 text-[13px] font-medium text-accent" onClick={() => onFree(d.date, d.free[0]!.start, d.free[0]!.resource)}><Plus className="size-4" aria-hidden />{t('apt.quick.open')}</button> : null}
                        </header>
                        {d.bookings.length === 0 ? <p className="py-1 text-[13px] text-ink-3">{d.closed ? t('apt.slot.closed', { reason: d.closed }) : t('apt.cal.empty')}</p> : (
                            <ul className="divide-y divide-line">
                                {d.bookings.map((a) => (
                                    <li key={a.id}>
                                        <button type="button" onClick={() => onOpen(a.id)} className="flex w-full items-center gap-3 py-2.5 text-start" data-testid="cal-booking">
                                            <span className="w-12 shrink-0 text-[15px] font-semibold tabular-nums text-ink" dir="ltr">{a.start}</span>
                                            <span className="min-w-0 flex-1"><span className="block truncate text-[14px] font-medium text-ink">{a.patient_name}</span><span className="block truncate text-[12px] text-ink-3">{aptType(a.type)} · {aptStatus(a.status)}</span></span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                ))}
            </div>
        );
    }

    return (
        <div className="overflow-x-auto rounded-2xl bg-surface shadow-[var(--shadow-sm)]" data-testid="cal-week">
            <div className="grid min-w-[46rem]" style={{ gridTemplateColumns: '3.5rem repeat(7, minmax(0, 1fr))' }}>
                <div className="border-b border-line" />
                {all.map((d) => (
                    <div key={d.date} className={cn('border-s border-b border-line px-2 py-2 text-center', d.date === now && 'bg-accent-soft')}>
                        <p className={cn('text-[12px]', d.date === now ? 'text-accent' : 'text-ink-3')}>{weekday(d.date)}</p>
                        <p className={cn('text-[17px] leading-tight font-semibold tabular-nums', d.date === now ? 'text-accent' : 'text-ink')}>{Number(d.date.slice(8))}</p>
                    </div>
                ))}
                <div className="relative" style={{ height: hours.length * ROW }}>
                    {hours.map((h, i) => (i === 0 ? null : <span key={h} dir="ltr" className="absolute end-2 -translate-y-1/2 text-[11px] tabular-nums text-ink-3" style={{ top: i * ROW }}>{hour(h)}</span>))}
                </div>
                {all.map((d) => (
                    <div key={d.date} role="group" aria-label={dayLabel(d.date)} className={cn('relative border-s border-line', d.closed && 'bg-surface-2')} style={{ height: hours.length * ROW }}>
                        {hours.map((h, i) => {
                            const free = onFree ? d.free.find((s) => Math.floor(minutes(s.start) / 60) === h) : undefined;
                            const cls = 'absolute inset-x-0 border-t border-line';
                            const at = { top: i * ROW, height: ROW };
                            return free && onFree ? (
                                <button key={h} type="button" data-testid="week-free" aria-label={`${t('apt.quick.open')}: ${dayLabel(d.date)} ${free.start}`} onClick={() => onFree(d.date, free.start, free.resource)}
                                    className={cn(cls, 'group grid place-items-center transition hover:bg-accent-soft focus-visible:bg-accent-soft')} style={at}>
                                    <Plus className="size-4 text-accent opacity-0 group-hover:opacity-100 group-focus-visible:opacity-100" aria-hidden />
                                </button>
                            ) : <div key={h} className={cls} style={at} />;
                        })}
                        {d.closed ? <p className="absolute inset-x-1 top-3 text-center text-[12px] text-ink-2">{t('apt.slot.closed', { reason: d.closed })}</p> : null}
                        {lanes(d.bookings, least).map(({ a, lane, of }) => {
                            const height = Math.max(least, ((minutes(a.end) - minutes(a.start)) / 60) * ROW - 2);
                            return (
                                <button key={a.id} type="button" onClick={() => onOpen(a.id)} data-testid="cal-booking" title={`${a.start} ${a.patient_name} (${aptType(a.type)}, ${aptStatus(a.status)})`}
                                    className={cn('absolute overflow-hidden rounded-[8px] border-s-[3px] bg-clip-padding px-1.5 py-0.5 text-start text-[12px] leading-tight transition hover:brightness-95', look(a))}
                                    style={{ top: ((minutes(a.start) - from * 60) / 60) * ROW + 1, height, insetInlineStart: `${(lane / of) * 100}%`, width: `calc(${100 / of}% - 2px)` }}>
                                    <span dir="auto" className="block truncate font-semibold"><span dir="ltr" className="tabular-nums">{a.start}</span> {a.patient_name}</span>
                                    {height > least + 12 ? <span className="block truncate">{aptType(a.type)}</span> : null}
                                </button>
                            );
                        })}
                    </div>
                ))}
            </div>
        </div>
    );
}
