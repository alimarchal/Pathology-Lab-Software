import { useEffect, useState } from 'react';
import { CalendarClock, CheckCircle2, XCircle } from 'lucide-react';
import { PublicShell } from '@/components/appointments/PublicShell';
import { SlotPicker } from '@/components/appointments/SlotPicker';
import { Button, Card } from '@/components/ui';
import { DateField } from '@/components/form';
import { HttpError, http } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { aptStatus, aptType, today } from '@/lib/appointments';
import type { DaySlots } from '@/types/appointments';

interface View {
    lab: string;
    branch: string;
    name: string;
    appointment_no: string;
    status: string;
    type: string;
    date: string;
    time: string;
    when: string;
    can_change: boolean;
    too_late: boolean;
    cutoff_minutes: number;
    urls: { slots: string; reschedule: string; cancel: string } | null;
}

/** Patient-facing manage page behind a signed link. Shows first name and time only; no phone, MRN, tests or address. */
export default function PublicAppointment({ appointment }: { appointment: View }) {
    const { t } = useI18n();
    const [a, setA] = useState(appointment);
    const [mode, setMode] = useState<'view' | 'move' | 'cancel'>('view');
    const [date, setDate] = useState(a.date);
    const [day, setDay] = useState<DaySlots | null>(null);
    const [start, setStart] = useState('');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [note, setNote] = useState<string | null>(null);

    useEffect(() => {
        if (mode !== 'move' || !a.urls) return;
        const u = new URL(a.urls.slots);
        u.searchParams.set('date', date);
        http<{ data: DaySlots }>('GET', u.toString()).then((r) => { setDay(r.data); setStart((c) => (r.data.slots.some((s) => s.start === c && s.open > 0) ? c : (r.data.slots.find((s) => s.open > 0)?.start ?? ''))); }).catch(() => setDay(null));
    }, [mode, date, a.urls]);

    const send = async (url: string, body: Record<string, unknown>, ok: string) => {
        setBusy(true);
        setErr(null);
        try {
            const r = await http<{ data: View }>('POST', url, { body });
            setA(r.data);
            setMode('view');
            setNote(ok);
        } catch (e) {
            setErr(e instanceof HttpError ? e.message : t('common.loadError'));
        } finally {
            setBusy(false);
        }
    };

    const closed = a.status === 'cancelled';
    return (
        <PublicShell title={t('pub.title')} lab={a.lab}>
            <Card className="p-6" data-testid="public-appointment">
                <p className="text-[13px] text-ink-3">{a.lab}{a.branch ? ` · ${a.branch}` : ''}</p>
                <h1 className="mt-1 text-xl font-semibold tracking-tight text-ink">{t('pub.hello', { name: a.name })}</h1>
                <div className="mt-4 flex items-start gap-3 rounded-xl bg-surface-2 p-4">
                    {closed ? <XCircle className="mt-0.5 size-5 text-danger" aria-hidden /> : <CalendarClock className="mt-0.5 size-5 text-accent" aria-hidden />}
                    <div>
                        <p className="text-[15px] font-semibold text-ink" data-testid="public-when">{a.when}</p>
                        <p className="text-[13px] text-ink-2">{aptType(a.type)} · <span data-testid="public-status">{aptStatus(a.status)}</span></p>
                        <p className="ltr-iso text-xs text-ink-3">{a.appointment_no}</p>
                    </div>
                </div>
                {note ? <p role="status" className="mt-4 flex items-center gap-2 text-[14px] text-success"><CheckCircle2 className="size-4" aria-hidden />{note}</p> : null}
                {a.too_late ? <p className="mt-4 text-[14px] text-ink-2" data-testid="public-late">{t('pub.tooLate')}</p> : null}
                {err ? <p role="alert" className="mt-4 text-[14px] text-danger" data-testid="public-error">{err}</p> : null}

                {mode === 'view' && a.can_change && a.urls ? (
                    <div className="mt-5 flex flex-wrap gap-2">
                        <Button variant="primary" onClick={() => setMode('move')} data-testid="public-move">{t('apt.reschedule')}</Button>
                        <Button onClick={() => setMode('cancel')} data-testid="public-cancel">{t('pub.cancel')}</Button>
                    </div>
                ) : null}
                {mode === 'move' && a.urls ? (
                    <div className="mt-5 flex flex-col gap-4">
                        <DateField label={t('apt.field.date')} value={date} onChange={(v) => { setDate(v); setStart(''); }} min={today()} />
                        <SlotPicker label={t('apt.field.slot')} slots={day?.slots ?? []} value={start} onChange={setStart} closed={day?.closed} />
                        <div className="flex gap-2">
                            <Button onClick={() => setMode('view')}>{t('common.cancel')}</Button>
                            <Button variant="primary" loading={busy} disabled={start === ''} onClick={() => void send(a.urls!.reschedule, { date, slot_start: start }, t('pub.moved'))} data-testid="public-move-save">{t('apt.reschedule')}</Button>
                        </div>
                    </div>
                ) : null}
                {mode === 'cancel' && a.urls ? (
                    <div className="mt-5 flex flex-col gap-3">
                        <p className="text-[14px] text-ink">{t('pub.cancelAsk')}</p>
                        <div className="flex gap-2">
                            <Button onClick={() => setMode('view')}>{t('pub.keep')}</Button>
                            <Button variant="danger" loading={busy} onClick={() => void send(a.urls!.cancel, {}, t('pub.cancelled'))} data-testid="public-cancel-yes">{t('pub.cancel')}</Button>
                        </div>
                    </div>
                ) : null}
            </Card>
        </PublicShell>
    );
}
