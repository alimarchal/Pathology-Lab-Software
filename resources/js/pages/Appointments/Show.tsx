import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Ban, CalendarClock, Check, ClipboardList, MessageCircle, Send, Truck, UserCheck, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { RowActions } from '@/components/datalist/RowActions';
import { AptStatusBadge } from '@/components/appointments/AptBits';
import { SlotPicker } from '@/components/appointments/SlotPicker';
import { KeyValue, SectionTitle } from '@/components/counter/CounterBits';
import { useFeature, usePermission } from '@/lib/permissions';
import { DateField, useConfirm } from '@/components/form';
import { Badge, Button, Card, Input, LinkButton, Sheet, useToast } from '@/components/ui';
import { HttpError, api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { useMoney, ageLabel } from '@/lib/counter';
import { formatDate } from '@/lib/format';
import { aptSource, aptStatus, aptType, dayLabel, today } from '@/lib/appointments';
import type { AptAction, AptDetail, DaySlots } from '@/types/appointments';

const PATH: Record<AptAction, string> = { confirmed: 'confirm', arrived: 'arrive', dispatched: 'dispatch', collected: 'collect', completed: 'complete', no_show: 'no-show', cancelled: 'cancel', reminded: 'confirm' };
const ICON = { confirmed: Check, arrived: UserCheck, dispatched: Truck, collected: ClipboardList, completed: Check, no_show: Ban, cancelled: X, reminded: Send } as const;

export default function AppointmentShow({ appointment: a }: { appointment: AptDetail }) {
    const waOn = useFeature('whatsapp');
    const { can } = usePermission();
    const { t } = useI18n();
    const money = useMoney();
    const toast = useToast();
    const confirm = useConfirm();
    const [busy, setBusy] = useState<string | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const [moving, setMoving] = useState(false);

    const run = async (key: string, fn: () => Promise<unknown>, ok: string) => {
        setBusy(key);
        setErr(null);
        try {
            await fn();
            toast.success(ok);
            router.reload({ preserveScroll: true } as Parameters<typeof router.reload>[0]);
        } catch (e) {
            setErr(e instanceof HttpError ? e.message : t('common.loadError'));
        } finally {
            setBusy(null);
        }
    };

    const act = async (to: AptAction) => {
        if (to === 'cancelled') {
            const r = await confirm({ title: t('apt.cancel.title'), description: t('apt.cancel.desc'), confirmLabel: t('apt.cancel.confirm'), danger: true, reason: { required: true, minLength: 3, label: t('apt.cancel.reason') } });
            if (!r.confirmed) return;
            await run(to, () => api.post(`/appointments/${a.id}/cancel`, { reason: r.reason }), t('apt.toast.cancelled'));
            return;
        }
        if (to === 'no_show') {
            const r = await confirm({ title: t('apt.noShow.title'), confirmLabel: t('apt.status.no_show'), danger: true });
            if (!r.confirmed) return;
        }
        await run(to, () => api.post(`/appointments/${a.id}/${PATH[to]}`, {}), t('apt.toast.updated'));
    };

    const convert = () =>
        run('convert', async () => {
            const r = await api.post<{ data: { order: { id: string } } }>(`/appointments/${a.id}/convert`, {});
            router.visit(`/orders/${r.data.order.id}`);
        }, t('apt.toast.converted'));

    const remind = () => run('remind', () => api.post(`/appointments/${a.id}/remind`, {}), t('apt.toast.reminded'));

    const openWhatsApp = async () => {
        try {
            const r = await api.get<{ data: { whatsapp_url: string | null } }>(`/appointments/${a.id}/message`);
            if (r.data.whatsapp_url) window.open(r.data.whatsapp_url, '_blank', 'noopener');
            else toast.error(t('apt.noPhone'));
        } catch {
            toast.error(t('common.loadError'));
        }
    };

    const actions = a.actions.filter((x) => x !== 'reminded');
    const steps = actions.filter((x) => x !== 'cancelled' && x !== 'no_show');
    const facts = [
        { label: t('apt.field.source'), value: aptSource(a.source) },
        { label: t('apt.field.address'), value: [a.address, a.city].filter(Boolean).join(', ') },
        { label: t('apt.field.charge'), value: Number(a.visit_charge) > 0 ? money(a.visit_charge) : null },
        { label: t('apt.field.advance'), value: Number(a.advance.amount) > 0 ? money(a.advance.amount) : null },
        { label: t('apt.field.notes'), value: a.notes },
        { label: t('apt.override.reason'), value: a.capacity_override_reason },
        { label: t('apt.rescheduled'), value: a.reschedule_count > 0 ? a.reschedule_count : null },
    ].filter((x) => x.value);

    return (
        <AppLayout
            title={a.appointment_no}
            subtitle={
                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="text-[14px] font-medium text-ink" data-testid="apt-patient">{can('patients.view') ? <Link href={`/patients/${a.patient.id}`} className="text-accent hover:underline">{a.patient.name}</Link> : a.patient.name}</span>
                    <span>
                        <span className="ltr-iso">{a.patient.mrn}</span>
                        {a.patient.sex ? ` · ${t(`patient.${a.patient.sex}` as 'patient.male')}` : ''}
                        {a.patient.dob ? ` · ${ageLabel(a.patient.dob)}` : ''}
                        {a.patient.phone ? <> · <span dir="ltr" className="ltr-iso">{a.patient.phone}</span></> : null}
                    </span>
                    <AptStatusBadge status={a.status} />
                    {a.order ? <Badge tone="success">{t('apt.converted')}</Badge> : null}
                </span>
            }
            actions={
                <div className="flex flex-wrap items-center gap-2" data-testid="apt-actions">
                    <RowActions
                        actions={[
                            { key: 'remind', label: t('apt.remind'), icon: <Send className="size-4 text-ink-3" aria-hidden />, onClick: () => void remind(), hidden: !a.can.remind, disabled: busy !== null },
                            { key: 'wa', label: t('apt.quick.whatsapp'), icon: <MessageCircle className="size-4 text-ink-3" aria-hidden />, onClick: () => void openWhatsApp(), hidden: !a.can.remind || !waOn },
                            { key: 'no_show', label: t('apt.act.no_show'), icon: <Ban className="size-4 text-ink-3" aria-hidden />, onClick: () => void act('no_show'), hidden: !actions.includes('no_show'), disabled: busy !== null },
                            { key: 'cancel', label: t('apt.act.cancelled'), icon: <X className="size-4" aria-hidden />, danger: true, onClick: () => void act('cancelled'), hidden: !actions.includes('cancelled') && !a.can.cancel, disabled: busy !== null },
                        ]}
                    />
                    {a.order ? <span data-testid="apt-order-link"><LinkButton href={`/orders/${a.order.id}`}><span className="ltr-iso">{a.order.order_no}</span></LinkButton></span> : null}
                    {a.can.reschedule ? <Button icon={<CalendarClock className="size-4" aria-hidden />} onClick={() => setMoving(true)} data-testid="apt-reschedule">{t('apt.reschedule')}</Button> : null}
                    {steps.map((x, i) => {
                        const I = ICON[x];
                        return <Button key={x} variant={i === 0 && !a.can.convert ? 'primary' : 'secondary'} icon={<I className="size-4" aria-hidden />} loading={busy === x} onClick={() => void act(x)} data-testid={`apt-act-${x}`}>{t(`apt.act.${x}` as 'apt.act.confirmed')}</Button>;
                    })}
                    {a.can.convert ? <Button variant="primary" onClick={() => void convert()} loading={busy === 'convert'} data-testid="apt-convert">{t('apt.convert')}</Button> : null}
                </div>
            }
        >
            {err ? <p role="alert" className="mb-4 rounded-xl bg-danger-soft px-4 py-3 text-[14px] text-danger" data-testid="apt-error">{err}</p> : null}
            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                <Card className="min-w-0 divide-y divide-line">
                    <section className="p-5">
                        <p className="text-[17px] font-semibold text-ink" data-testid="apt-when">{dayLabel(a.date)} · <span dir="ltr" className="tabular-nums">{a.slot_start}-{a.slot_end}</span></p>
                        <p className="mt-0.5 text-[14px] text-ink-2">{aptType(a.type)}{a.resource ? ` · ${a.resource.name}` : ''}</p>
                    </section>
                    <section className="p-5">
                        <SectionTitle>{t('apt.tests')}</SectionTitle>
                        {a.items.length === 0 ? <p className="text-[14px] text-ink-3">{t('apt.testsNone')}</p> : (
                            <ul className="divide-y divide-line">
                                {a.items.map((i) => (
                                    <li key={i.id} className="flex items-center justify-between gap-3 py-2.5 text-[14px]">
                                        <span className="min-w-0"><span className="ltr-iso me-2 text-[13px] text-ink-3">{i.code}</span>{i.name}</span>
                                        <span className="tabular-nums text-ink-2">{money(i.est_price)}</span>
                                    </li>
                                ))}
                                <li className="flex justify-between pt-3 text-[14px] font-semibold"><span>{t('apt.estimate')}</span><span className="tabular-nums">{money(a.estimated_total)}</span></li>
                            </ul>
                        )}
                    </section>
                    {a.prep.length > 0 ? (
                        <section className="p-5" data-testid="apt-prep">
                            <SectionTitle>{t('apt.quick.prep')}</SectionTitle>
                            <ul className="list-disc ps-5 text-[14px] text-ink-2">{a.prep.map((p) => <li key={p}>{p}</li>)}</ul>
                        </section>
                    ) : null}
                    <section className="p-5">
                        <SectionTitle>{t('apt.history')}</SectionTitle>
                        <ol className="divide-y divide-line" data-testid="apt-history">
                            {a.history.map((h) => (
                                <li key={h.id} className="flex gap-3 py-2.5 text-[13px]">
                                    <span className="w-36 shrink-0 tabular-nums text-ink-3">{formatDate(h.at, true)}</span>
                                    <span className="min-w-0 text-ink">
                                        {h.to ? aptStatus(h.to) : h.event.replace(/_/g, ' ')}
                                        {h.from && h.to ? <span className="text-ink-3"> ← {aptStatus(h.from)}</span> : null}
                                        {h.reason ? <span className="block text-ink-2">{h.reason}</span> : null}
                                        {h.actor ? <span className="block text-xs text-ink-3">{h.actor}</span> : null}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </section>
                </Card>
                <Card className="min-w-0 divide-y divide-line">
                    <section className="p-5">
                        <SectionTitle>{t('apt.details')}</SectionTitle>
                        <dl className="flex flex-col gap-3">{facts.map((x) => <KeyValue key={x.label} label={x.label}><span className="whitespace-pre-line">{x.value}</span></KeyValue>)}</dl>
                    </section>
                    <section className="p-5">
                        <SectionTitle>{t('apt.messages')}</SectionTitle>
                        {a.messages.length === 0 ? <p className="text-[14px] text-ink-3">{t('apt.messagesNone')}</p> : (
                            <ul className="flex flex-col gap-2 text-[14px]" data-testid="apt-messages">
                                {a.messages.map((m) => (
                                    <li key={m.id} className="flex items-center justify-between gap-2">
                                        <span>{t(`apt.msg.${m.kind}` as 'apt.msg.confirmation')} · {m.channel}</span>
                                        <Badge tone={m.status === 'sent' ? 'success' : m.status === 'failed' ? 'danger' : 'neutral'}>{t(`apt.msgStatus.${m.status}` as 'apt.msgStatus.sent')}</Badge>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                </Card>
            </div>
            {moving ? <RescheduleSheet a={a} onClose={() => setMoving(false)} onDone={() => { setMoving(false); toast.success(t('apt.toast.moved')); router.reload({ preserveScroll: true } as Parameters<typeof router.reload>[0]); }} /> : null}
        </AppLayout>
    );
}

function RescheduleSheet({ a, onClose, onDone }: { a: AptDetail; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const [date, setDate] = useState(a.date);
    const [start, setStart] = useState('');
    const [day, setDay] = useState<DaySlots | null>(null);
    const [reason, setReason] = useState('');
    const [override, setOverride] = useState(false);
    const [overrideReason, setOverrideReason] = useState('');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: DaySlots }>('/appointments/availability', { type: a.type, date, ...(a.resource ? { resource_id: a.resource.id } : {}), ...(a.type === 'lab_visit' ? {} : {}) }, ac.signal)
            .then((r) => { setDay(r.data); setStart((c) => (r.data.slots.some((s) => s.start === c && s.open > 0 && !s.past) ? c : (r.data.slots.find((s) => s.open > 0 && !s.past)?.start ?? ''))); })
            .catch(() => undefined);
        return () => ac.abort();
    }, [date, a.type, a.resource]);

    const save = async () => {
        setBusy(true);
        setErr(null);
        try {
            await api.post(`/appointments/${a.id}/reschedule`, { date, slot_start: start, ...(a.resource ? { resource_id: a.resource.id } : {}), ...(reason ? { reason } : {}), ...(override ? { override_reason: overrideReason } : {}) });
            onDone();
        } catch (e) {
            if (e instanceof HttpError && (e.reason === 'slot_full' || e.reason === 'day_full') && a.can.override) { setOverride(true); setErr(t('apt.err.fullOverride')); }
            else setErr(e instanceof HttpError ? e.message : t('common.loadError'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Sheet open onClose={onClose} title={t('apt.reschedule')} description={`${a.appointment_no} · ${a.patient.name}`}
            footer={<>
                {err ? <p role="alert" className="basis-full text-[13px] text-danger" data-testid="reschedule-error">{err}</p> : null}
                {override ? <Input label={t('apt.override.reason')} value={overrideReason} onChange={(e) => setOverrideReason(e.target.value)} className="basis-full" required /> : null}
                <Button onClick={onClose}>{t('common.cancel')}</Button>
                <Button variant="primary" onClick={() => void save()} loading={busy} disabled={start === '' || (override && overrideReason.trim().length < 3)} data-testid="reschedule-save">{t('apt.reschedule')}</Button>
            </>}>
            <div className="flex flex-col gap-4">
                <DateField label={t('apt.field.date')} value={date} onChange={(v) => { setDate(v); setStart(''); }} min={today()} data-testid="reschedule-date" />
                <SlotPicker label={t('apt.field.slot')} slots={day?.slots ?? []} value={start} onChange={setStart} allowFull={a.can.override} closed={day?.closed} />
                <Input label={t('apt.reschedule.reason')} value={reason} onChange={(e) => setReason(e.target.value)} />
            </div>
        </Sheet>
    );
}
