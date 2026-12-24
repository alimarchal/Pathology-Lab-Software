import { useCallback, useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AptStatusBadge, AptTabs, DayNav } from '@/components/appointments/AptBits';
import { WeekCalendar, type WeekDay } from '@/components/appointments/WeekCalendar';
import { Button, Card, Tabs } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { APT_CHANGED_EVENT, dayLabel, openQuickBook, shiftDay } from '@/lib/appointments';
import type { AptChannel, AptResource, CalendarColumn } from '@/types/appointments';
import { cn } from '@/lib/cn';
import { Can, usePermission } from '@/lib/permissions';

interface Props {
    date: string;
    channel: AptChannel;
    resources: AptResource[];
}
interface Payload {
    date: string;
    channel: AptChannel;
    columns: CalendarColumn[];
}

const TYPE_OF: Record<AptChannel, 'lab_visit' | 'home_collection' | 'imaging'> = { lab: 'lab_visit', home: 'home_collection', imaging: 'imaging' };

type View = 'day' | 'week';
const VIEW_KEY = 'appointments.calendar.view';
const savedView = (): View => { try { return localStorage.getItem(VIEW_KEY) === 'day' ? 'day' : 'week'; } catch { return 'week'; } };
const monday = (d: string) => shiftDay(d, -((new Date(`${d}T00:00:00`).getDay() + 6) % 7));

/** Week timetable, or one day with a column per room / scanner / route. Free time opens the booking dialog filled in with that slot. */
export default function Calendar({ date, channel }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [view, setView] = useState<View>(savedView);
    const [week, setWeek] = useState<WeekDay[] | null>(null);
    const [data, setData] = useState<Payload | null>(null);
    const [error, setError] = useState<string | null>(null);

    const go = useCallback((d: string, c: AptChannel) => router.get('/appointments/calendar', { date: d, channel: c }, { preserveState: false, preserveScroll: true }), []);

    const pickView = (v: View) => {
        setView(v);
        try { localStorage.setItem(VIEW_KEY, v); } catch { /* storage unavailable */ }
    };

    const load = useCallback(() => {
        if (view === 'week') {
            const first = monday(date);
            Promise.all(Array.from({ length: 7 }, (_, i) => api.get<Payload>('/appointments/calendar', { date: shiftDay(first, i), channel })))
                .then((r) => { setWeek(r.map((d) => ({ date: d.date, columns: d.columns }))); setError(null); })
                .catch((e: Error) => setError(e.message));
            return;
        }
        api.get<Payload>('/appointments/calendar', { date, channel })
            .then((r) => { setData(r); setError(null); })
            .catch((e: Error) => setError(e.message));
    }, [date, channel, view]);

    useEffect(() => {
        setData(null);
        setWeek(null);
        load();
        window.addEventListener(APT_CHANGED_EVENT, load);
        return () => window.removeEventListener(APT_CHANGED_EVENT, load);
    }, [load]);

    const starts = useMemo(() => {
        const set = new Set<string>();
        data?.columns.forEach((c) => { c.slots.forEach((s) => set.add(s.start)); c.appointments.forEach((a) => set.add(a.start)); });
        return [...set].sort();
    }, [data]);

    const channels: Array<{ key: AptChannel; label: string }> = [
        { key: 'lab', label: t('apt.ch.lab') },
        { key: 'home', label: t('apt.ch.home') },
        { key: 'imaging', label: t('apt.ch.imaging') },
    ];
    const allClosed = data !== null && data.columns.length > 0 && data.columns.every((c) => c.closed);

    return (
        <AppLayout
            title={t('nav.i.appointments')}
            subtitle={<span data-testid="cal-day">{view === 'week' ? `${dayLabel(monday(date))} – ${dayLabel(shiftDay(monday(date), 6))}` : dayLabel(date)}</span>}
            actions={<Can perm="appointments.create"><Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => openQuickBook({ date, type: TYPE_OF[channel] })}>{t('apt.quick.open')}</Button></Can>}
        >
            <AptTabs current="calendar" />
            <div className="no-print mb-4 flex flex-wrap items-end justify-between gap-3">
                <DayNav date={date} step={view === 'week' ? 7 : 1} onChange={(d) => go(d, channel)} />
                <div className="flex flex-wrap gap-2">
                    <Tabs<View> items={[{ key: 'day', label: t('apt.cal.day') }, { key: 'week', label: t('apt.cal.week') }]} value={view} onChange={pickView} />
                    <Tabs<AptChannel> items={channels} value={channel} onChange={(c) => go(date, c)} />
                </div>
            </div>

            {error ? <Card className="p-6 text-danger" role="alert">{error}</Card> : null}
            {!(view === 'week' ? week : data) && !error ? <Card className="p-6 text-ink-3">{t('common.loading')}</Card> : null}
            {view === 'week' && week ? (
                <WeekCalendar days={week} onOpen={(id) => router.visit(`/appointments/${id}`)}
                    onFree={can('appointments.create') ? (d, start, resource) => openQuickBook({ date: d, slot_start: start, type: TYPE_OF[channel], resource_id: resource }) : undefined} />
            ) : null}
            {data && data.columns.length === 0 ? <Card className="p-6 text-ink-2">{t('apt.cal.noResources')}</Card> : null}
            {allClosed ? <Card className="p-6 text-ink-2" role="status">{t('apt.slot.closed', { reason: data.columns[0]!.closed ?? '' })}</Card> : null}

            {data && data.columns.length > 0 && !allClosed ? (
                <Card className="overflow-x-auto" data-testid="cal-grid">
                    <table className="w-full min-w-[480px] border-separate border-spacing-0 text-[13px]">
                        <thead>
                            <tr>
                                <th scope="col" className="sticky start-0 z-10 w-20 border-b border-line bg-surface px-3 py-2.5 text-start text-xs font-semibold text-ink-3">{t('apt.cal.time')}</th>
                                {data.columns.map((c, i) => (
                                    <th key={c.resource?.id ?? `b${i}`} scope="col" className="min-w-[180px] border-b border-s border-line px-3 py-2.5 text-start">
                                        <span className="block text-[14px] font-semibold text-ink">{c.resource?.name ?? t(channel === 'home' ? 'apt.anyRoute' : 'apt.cal.branch')}</span>
                                        {c.daily ? <span className="text-xs font-normal text-ink-3">{t('apt.routeDay', { booked: c.daily.booked, capacity: c.daily.capacity })}</span> : null}
                                        {c.closed ? <span className="text-xs font-normal text-warning">{c.closed}</span> : null}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {starts.map((st) => (
                                <tr key={st}>
                                    <th scope="row" className="sticky start-0 z-10 border-b border-line bg-surface px-3 py-2 text-start align-top font-medium tabular-nums text-ink-2"><span dir="ltr">{st}</span></th>
                                    {data.columns.map((c, i) => {
                                        const slot = c.slots.find((s) => s.start === st);
                                        const here = c.appointments.filter((a) => a.start === st);
                                        const room = slot && !slot.past && slot.open > 0 && !c.closed;
                                        return (
                                            <td key={c.resource?.id ?? `b${i}`} className="border-b border-s border-line p-1.5 align-top" data-slot={st}>
                                                <div className="flex flex-col gap-1">
                                                    {here.map((a) => (
                                                        <button key={a.id} type="button" onClick={() => router.visit(`/appointments/${a.id}`)} data-testid="cal-booking"
                                                            className={cn('flex w-full flex-col gap-0.5 rounded-lg px-2.5 py-1.5 text-start ring-1 ring-line transition hover:bg-hover', a.status === 'cancelled' || a.status === 'no_show' ? 'opacity-60' : 'bg-surface-2')}>
                                                            <span className="flex items-center justify-between gap-2"><span className="truncate font-medium text-ink">{a.patient_name}</span><AptStatusBadge status={a.status} /></span>
                                                            <span className="ltr-iso text-xs text-ink-3">{a.appointment_no} · {a.patient_mrn}</span>
                                                        </button>
                                                    ))}
                                                    {room ? (
                                                        <button type="button" data-testid="cal-free" 
                                                            onClick={() => openQuickBook({ date, slot_start: st, type: TYPE_OF[channel], resource_id: c.resource?.id })}
                                                            className="flex h-8 w-full items-center justify-center gap-1 rounded-lg text-xs text-ink-3 transition hover:bg-accent-soft hover:text-accent focus-visible:outline-2 focus-visible:outline-accent">
                                                            <Plus className="size-3.5" aria-hidden /><span className="sr-only">{st}</span>{slot.capacity > 1 ? t('apt.slot.left', { n: slot.open }) : t('apt.slot.free')}
                                                        </button>
                                                    ) : slot && slot.open === 0 && here.length === 0 ? <span className="px-2 text-xs text-ink-3">{t('apt.slot.full')}</span> : null}
                                                </div>
                                            </td>
                                        );
                                    })}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </Card>
            ) : null}
        </AppLayout>
    );
}
