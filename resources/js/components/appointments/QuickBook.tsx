import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { router, usePage } from '@inertiajs/react';
import { CalendarPlus, Check, MessageCircle, Plus, X } from 'lucide-react';
import { Badge, Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { AsyncSelect, DateField, MoneyInput, PhoneInput, endpointLoader, referrerLoader, type AsyncOption } from '@/components/form';
import { FamilyMemberSheet } from '@/components/counter/FamilyMemberSheet';
import { PatientCardBody, PatientFinder } from '@/components/counter/PatientFinder';
import { RepeatBadge, PreviousResultSheet, useRepeatCheck } from '@/components/counter/RepeatBadge';
import { TestPicker } from '@/components/counter/TestPicker';
import { DayStrip, SlotPicker } from '@/components/appointments/SlotPicker';
import { HttpError, api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { useFeature, usePermission } from '@/lib/permissions';
import { useMoney } from '@/lib/counter';
import { APT_CHANGED_EVENT, QUICK_BOOK_EVENT, aptSource, aptType, dayLabel, shiftDay, today, type QuickBookPrefill } from '@/lib/appointments';
import { APT_SOURCES, APT_TYPES, type AptResource, type AptType, type DaySlots } from '@/types/appointments';
import type { CatalogItem } from '@/types/counter';
import type { PatientCard, RepeatTest } from '@/types/household';
import type { SharedProps } from '@/types/shared';
import { cn } from '@/lib/cn';

const centreLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/collection-centres/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const corporateLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/corporate-clients/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const key = (i: { type: string; id: string }) => `${i.type}:${i.id}`;

interface Booked {
    id: string;
    appointment_no: string;
    date: string;
    slot_start: string;
    whatsapp_url: string | null;
    prep: string[];
}

type Picked = PatientCard;

/** Header button + Alt+B shortcut + the drawer itself. Mounted once in AppLayout; any page can open it with openQuickBook({date, slot_start, ...}). */
export function QuickBookLauncher() {
    const { t } = useI18n();
    const { can } = usePermission();
    const [open, setOpen] = useState(false);
    const [prefill, setPrefill] = useState<QuickBookPrefill | undefined>();
    const allowed = can('appointments.create');

    useEffect(() => {
        if (!allowed) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.altKey && !e.ctrlKey && !e.metaKey && e.code === 'KeyB') {
                e.preventDefault();
                setPrefill(undefined);
                setOpen(true);
            }
        };
        const onOpen = (e: Event) => {
            setPrefill((e as CustomEvent<QuickBookPrefill | undefined>).detail);
            setOpen(true);
        };
        window.addEventListener('keydown', onKey);
        window.addEventListener(QUICK_BOOK_EVENT, onOpen);
        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener(QUICK_BOOK_EVENT, onOpen);
        };
    }, [allowed]);

    const close = useCallback(() => setOpen(false), []);
    if (!allowed) return null;
    return (
        <>
            <button
                type="button"
                onClick={() => { setPrefill(undefined); setOpen(true); }}
                data-testid="quick-book-open"
                aria-keyshortcuts="Alt+B"
                title={`${t('apt.quick.open')} (Alt+B)`}
                className="inline-flex h-9 shrink-0 items-center gap-2 rounded-[10px] bg-accent-soft px-3 text-[13px] font-medium text-accent transition hover:brightness-95 max-md:w-9 max-md:justify-center max-md:px-0"
            >
                <CalendarPlus className="size-4" aria-hidden />
                <span className="max-md:sr-only">{t('apt.quick.open')}</span>
                <kbd className="rounded-md bg-surface px-1.5 py-0.5 text-[11px] text-ink-3 max-lg:hidden">Alt B</kbd>
            </button>
            {/* portal: the header is a backdrop-filter (glass) box, which would trap a fixed drawer inside the 56 px bar */}
            {open ? createPortal(<QuickBookDialog onClose={close} prefill={prefill} />, document.body) : null}
        </>
    );
}

function QuickBookDialog({ onClose, prefill }: { onClose: () => void; prefill?: QuickBookPrefill }) {
    const waOn = useFeature('whatsapp');
    const { t, locale } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const { can } = usePermission();
    const userId = usePage<SharedProps>().props.auth?.user.id ?? '';

    const [patient, setPatient] = useState<Picked | null>(null);
    const [fresh, setFresh] = useState<{ name: string; phone: string; age: string; sex: 'male' | 'female' | 'other' } | null>(null);
    const [familyAnchor, setFamilyAnchor] = useState<{ id: string; name: string; phone_hint: string | null } | null>(null);
    const [type, setType] = useState<AptType>(prefill?.type ?? 'lab_visit');
    const [date, setDate] = useState(prefill?.date ?? today());
    const [slotStart, setSlotStart] = useState(prefill?.slot_start ?? '');
    const [resources, setResources] = useState<AptResource[]>([]);
    const [resourceId, setResourceId] = useState(prefill?.resource_id ?? '');
    const [centre, setCentre] = useState<AsyncOption | null>(null);
    const [corporate, setCorporate] = useState<AsyncOption | null>(null);
    const [referrer, setReferrer] = useState<AsyncOption | null>(null);
    const [day, setDay] = useState<DaySlots | null>(null);
    const [loadingSlots, setLoadingSlots] = useState(false);
    const [nextFree, setNextFree] = useState<Array<{ date: string; start: string }>>([]);
    const [basket, setBasket] = useState<CatalogItem[]>([]);
    const [address, setAddress] = useState('');
    const [city, setCity] = useState('');
    const [charge, setCharge] = useState('');
    const [source, setSource] = useState('phone');
    const [notes, setNotes] = useState('');
    const [advance, setAdvance] = useState('');
    const [advanceMethod, setAdvanceMethod] = useState('cash');
    const [overrideReason, setOverrideReason] = useState('');
    const [needsOverride, setNeedsOverride] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [booked, setBooked] = useState<Booked | null>(null);
    const [viewTest, setViewTest] = useState<RepeatTest | null>(null);
    const [tests, setTests] = useState(false);
    const slotRef = useRef<HTMLDivElement>(null);
    // the drawer opens on today; when today has nothing left it jumps once to the first free day (unless the user or the calendar chose a date)
    const dateChosen = useRef(prefill?.date !== undefined);

    // the Sheet focuses its first control after mount; the one-box lookup must win (keyboard-first)
    useEffect(() => {
        const id = window.setTimeout(() => document.querySelector<HTMLElement>('[data-testid=patient-search]')?.focus(), 40);
        return () => window.clearTimeout(id);
    }, []);

    const canOverride = can('appointments.override');
    const repeat = useRepeatCheck(patient?.id ?? null, basket);
    const selectedKeys = useMemo(() => new Set(basket.map(key)), [basket]);
    const estimate = basket.reduce((s, i) => s + Number(i.price), 0) + (type === 'home_collection' ? Number(charge || 0) : 0);

    useEffect(() => {
        api.get<{ data: AptResource[] }>('/appointments/resources').then((r) => setResources(r.data)).catch(() => undefined);
    }, []);

    const kindOk = useCallback((r: AptResource) => (type === 'home_collection' ? r.kind === 'route' : type === 'imaging' ? r.kind !== 'route' : false), [type]);
    const choices = useMemo(() => resources.filter(kindOk), [resources, kindOk]);
    // a single route / scanner is picked for the user
    useEffect(() => {
        if (choices.length === 1 && !choices.some((c) => c.id === resourceId)) setResourceId(choices[0]!.id);
        if (choices.length > 0 && resourceId && !choices.some((c) => c.id === resourceId)) setResourceId('');
        if (type !== 'home_collection' && type !== 'imaging' && resourceId) setResourceId('');
    }, [choices, resourceId, type]);
    useEffect(() => {
        const r = resources.find((x) => x.id === resourceId);
        if (type === 'home_collection' && r) setCharge(Number(r.zone_charge) > 0 ? Number(r.zone_charge).toFixed(2) : '');
    }, [resourceId, resources, type]);

    // free slots of the chosen day / type / resource
    useEffect(() => {
        if (type === 'imaging' && !resourceId) {
            setDay(null);
            return;
        }
        const ac = new AbortController();
        setLoadingSlots(true);
        api.get<{ data: DaySlots }>('/appointments/availability', { type, date, ...(resourceId ? { resource_id: resourceId } : {}), ...(centre ? { collection_centre_id: centre.value } : {}) }, ac.signal)
            .then((r) => {
                setDay(r.data);
                setLoadingSlots(false);
                setSlotStart((cur) => {
                    const ok = r.data.slots.find((s) => s.start === cur && !s.past && (s.open > 0 || canOverride));
                    return ok ? cur : (r.data.slots.find((s) => !s.past && s.open > 0)?.start ?? '');
                });
            })
            .catch(() => !ac.signal.aborted && setLoadingSlots(false));
        return () => ac.abort();
    }, [type, date, resourceId, centre, canOverride]);

    useEffect(() => {
        if (!day || day.closed || day.slots.some((s) => !s.past && s.open > 0)) {
            setNextFree([]);
            return;
        }
        api.get<{ data: Array<{ date: string; start: string }> }>('/appointments/next-free', { type, from: shiftDay(date, 1), ...(resourceId ? { resource_id: resourceId } : {}) })
            .then((r) => {
                setNextFree(r.data);
                const first = r.data[0];
                if (first && !dateChosen.current) {
                    dateChosen.current = true;
                    setDate(first.date);
                    setSlotStart(first.start);
                }
            })
            .catch(() => undefined);
    }, [day, type, date, resourceId]);

    const choosePatient = (c: Picked) => {
        setPatient(c);
        setFresh(null);
        setErrors({});
        window.setTimeout(() => slotRef.current?.querySelector<HTMLElement>('[role=radio][tabindex="0"]')?.focus(), 60);
    };

    const body = () => {
        const b: Record<string, unknown> = { type, source, date, slot_start: slotStart };
        if (patient) b.patient_id = patient.id;
        else if (fresh) b.new_patient = { name: fresh.name.trim(), phone: fresh.phone || null, sex: fresh.sex, ...(fresh.age !== '' ? { age_years: Number(fresh.age) } : {}) };
        if (resourceId) b.resource_id = resourceId;
        if (basket.length) b.items = basket.map((i) => ({ type: i.type, id: i.id }));
        if (centre) b.collection_centre_id = centre.value;
        if (corporate) b.corporate_client_id = corporate.value;
        if (referrer) b.referrer_id = referrer.value;
        if (type === 'home_collection') Object.assign(b, { address: address.trim(), city: city.trim() || null, visit_charge: charge ? Number(charge) : 0 });
        if (notes.trim()) b.notes = notes.trim();
        if (Number(advance) > 0) Object.assign(b, { advance_amount: Number(advance), advance_method: advanceMethod });
        if (needsOverride && overrideReason.trim().length >= 3) b.override_reason = overrideReason.trim();
        if (fresh && !patient) b.confirm_household = true;
        return b;
    };

    const ready = (patient !== null || (fresh !== null && fresh.name.trim().length >= 2)) && slotStart !== '' && (type !== 'home_collection' || address.trim().length >= 3) && (type !== 'imaging' || resourceId !== '')
        && (type !== 'centre_visit' || centre !== null) && (type !== 'corporate' || corporate !== null);

    const save = async () => {
        if (!ready || saving) return;
        setSaving(true);
        setErrors({});
        setFormError(null);
        try {
            const r = await api.post<{ message: string; data: { id: string; appointment_no: string; date: string; slot_start: string } }>('/appointments', body());
            let msg: { text: string; whatsapp_url: string | null; prep: string[] } | null = null;
            try {
                msg = (await api.get<{ data: { text: string; whatsapp_url: string | null; prep: string[] } }>(`/appointments/${r.data.id}/message`)).data;
            } catch {
                msg = null;
            }
            setBooked({ ...r.data, whatsapp_url: msg?.whatsapp_url ?? null, prep: msg?.prep ?? [] });
            window.dispatchEvent(new CustomEvent(APT_CHANGED_EVENT));
            toast.success(t('apt.quick.booked', { no: r.data.appointment_no }));
        } catch (e) {
            if (e instanceof HttpError) {
                setErrors(e.firstErrors);
                if (e.reason === 'slot_full' || e.reason === 'day_full') {
                    setNeedsOverride(canOverride);
                    setFormError(t(canOverride ? 'apt.err.fullOverride' : 'apt.err.full'));
                } else if (e.reason === 'household_exists') setFormError(t('apt.err.household'));
                else setFormError(e.message);
            } else setFormError(t('common.loadError'));
        } finally {
            setSaving(false);
        }
    };

    // Ctrl/Cmd+Enter saves from anywhere in the drawer
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                e.preventDefault();
                void save();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    });

    const reset = () => {
        setBooked(null);
        setPatient(null);
        setFresh(null);
        setBasket([]);
        setNotes('');
        setAdvance('');
        setNeedsOverride(false);
        setOverrideReason('');
        setAddress('');
        setCity('');
    };

    const typeLabel = (x: AptType) => aptType(x);

    if (booked) {
        return (
            <Sheet open onClose={onClose} title={t('apt.quick.doneTitle')} footer={
                <>
                    <Button onClick={reset} data-testid="quick-book-another">{t('apt.quick.another')}</Button>
                    <Button variant="primary" onClick={() => { onClose(); router.visit(`/appointments/${booked.id}`); }} data-testid="quick-book-view">{t('apt.quick.view')}</Button>
                </>
            }>
                <div className="flex flex-col gap-4" data-testid="quick-book-done">
                    <div className="flex items-center gap-3 rounded-xl bg-success-soft p-4 text-success">
                        <Check className="size-6 shrink-0" aria-hidden />
                        <div>
                            <p className="text-[15px] font-semibold"><span className="ltr-iso" dir="ltr">{booked.appointment_no}</span></p>
                            <p className="text-[13px]">{dayLabel(booked.date)} · <span dir="ltr">{booked.slot_start}</span></p>
                        </div>
                    </div>
                    {booked.prep.length > 0 ? (
                        <div>
                            <h3 className="mb-1 text-[13px] font-semibold text-ink-2">{t('apt.quick.prep')}</h3>
                            <ul className="list-disc ps-5 text-[13px] text-ink-2">{booked.prep.map((p) => <li key={p}>{p}</li>)}</ul>
                        </div>
                    ) : null}
                    {waOn && booked.whatsapp_url ? (
                        <a href={booked.whatsapp_url} target="_blank" rel="noreferrer" className="inline-flex h-10 items-center justify-center gap-2 rounded-[10px] bg-success-soft px-4 text-sm font-medium text-success hover:brightness-95" data-testid="quick-book-wa">
                            <MessageCircle className="size-4" aria-hidden />{t('apt.quick.whatsapp')}
                        </a>
                    ) : null}
                </div>
            </Sheet>
        );
    }

    return (
        <>
            <Sheet
                open
                onClose={onClose}
                large
                title={t('apt.quick.title')}
                description={t('apt.quick.desc')}
                footer={
                    <>
                        {formError ? <p role="alert" className="me-auto basis-full text-[13px] text-danger" data-testid="quick-book-error">{formError}</p> : null}
                        {needsOverride ? (
                            <Input label={t('apt.override.reason')} value={overrideReason} onChange={(e) => setOverrideReason(e.target.value)} className="basis-full" data-testid="override-reason" required />
                        ) : null}
                        <Button onClick={onClose}>{t('common.cancel')}</Button>
                        <Button variant="primary" onClick={() => void save()} loading={saving} disabled={!ready || (needsOverride && overrideReason.trim().length < 3)} data-testid="quick-book-save">
                            {needsOverride ? t('apt.override.book') : t('apt.quick.save')}
                            <kbd className="ms-1 rounded px-1.5 ring-1 ring-white/50 py-0.5 text-[11px] max-sm:hidden">Ctrl ↵</kbd>
                        </Button>
                    </>
                }
            >
                <div className="grid gap-6 md:min-h-full md:grid-cols-[minmax(0,5fr)_minmax(0,6fr)] md:grid-rows-[auto_1fr] md:gap-x-8 xl:gap-x-10" data-testid="quick-book">
                    <div className="flex min-w-0 flex-col gap-6">
                    {/* 1. who */}
                    <section aria-label={t('apt.quick.who')}>
                        {patient ? (
                            <div className="flex items-start gap-3 rounded-xl bg-surface-2 p-3" data-testid="quick-book-patient">
                                <PatientCardBody p={patient} />
                                <Button size="sm" variant="ghost" onClick={() => setPatient(null)}>{t('apt.quick.change')}</Button>
                            </div>
                        ) : fresh ? (
                            <div className="flex flex-col gap-3 rounded-xl bg-surface-2 p-3" data-testid="quick-book-new">
                                <div className="flex items-center justify-between"><h3 className="text-[14px] font-semibold text-ink">{t('apt.quick.newCaller')}</h3><Button size="sm" variant="ghost" onClick={() => setFresh(null)}>{t('common.cancel')}</Button></div>
                                <Input label={t('patient.name')} value={fresh.name} onChange={(e) => setFresh({ ...fresh, name: e.target.value })} error={errors['new_patient.name']} required data-autofocus autoComplete="off" />
                                <PhoneInput label={t('patient.phone')} value={fresh.phone} onChange={(v) => setFresh({ ...fresh, phone: v })} error={errors['new_patient.phone']} />
                                <div className="grid grid-cols-2 gap-3">
                                    <Input label={t('patient.ageYears')} inputMode="numeric" value={fresh.age} onChange={(e) => setFresh({ ...fresh, age: e.target.value.replace(/\D/g, '').slice(0, 3) })} error={errors['new_patient.age_years']} />
                                    <Select label={t('patient.sex')} value={fresh.sex} onChange={(e) => setFresh({ ...fresh, sex: e.target.value as 'male' | 'female' | 'other' })} options={(['male', 'female', 'other'] as const).map((s) => ({ value: s, label: t(`patient.${s}`) }))} />
                                </div>
                            </div>
                        ) : (
                            <PatientFinder
                                autoFocus
                                onSelect={(c) => choosePatient(c)}
                                onAddFamily={(c) => setFamilyAnchor({ id: c.id, name: c.name, phone_hint: c.phone_hint })}
                                onNewPatient={() => setFresh({ name: '', phone: '', age: '', sex: 'male' })}
                            />
                        )}
                        {!patient && !fresh ? (
                            <button type="button" onClick={() => setFresh({ name: '', phone: '', age: '', sex: 'male' })} className="mt-2 inline-flex items-center gap-1.5 text-[13px] font-medium text-accent hover:underline" data-testid="quick-book-newcaller">
                                <Plus className="size-3.5" aria-hidden />{t('apt.quick.newCaller')}
                            </button>
                        ) : null}
                    </section>

                    {/* 2. what kind */}
                    <section aria-label={t('apt.quick.kind')}>
                        <div role="radiogroup" aria-label={t('apt.quick.kind')} className="flex flex-wrap gap-1.5" data-testid="quick-book-types">
                            {APT_TYPES.map((x) => (
                                <button key={x} type="button" role="radio" aria-checked={type === x} onClick={() => { setType(x); setSlotStart(''); setNeedsOverride(false); }}
                                    className={cn('h-10 rounded-full px-4 text-[14px] font-medium transition', type === x ? 'bg-accent-solid text-white shadow-sm' : 'bg-surface text-ink-2 ring-1 ring-line hover:bg-hover')}>
                                    {typeLabel(x)}
                                </button>
                            ))}
                        </div>
                        <div className="mt-3 grid gap-3">
                            {(type === 'imaging' || (type === 'home_collection' && choices.length > 0)) ? (
                                <Select label={type === 'imaging' ? t('apt.field.scanner') : t('apt.field.route')} value={resourceId} onChange={(e) => { setResourceId(e.target.value); setSlotStart(''); }} required={type === 'imaging'}
                                    options={[{ value: '', label: type === 'imaging' ? t('apt.choose') : t('apt.anyRoute') }, ...choices.map((r) => ({ value: r.id, label: r.name }))]} data-testid="quick-book-resource" />
                            ) : null}
                            {type === 'centre_visit' ? <AsyncSelect label={t('cn.order.centre')} value={centre} onChange={(o) => { setCentre(o); setSlotStart(''); }} loader={centreLoader} minChars={1} required /> : null}
                            {type === 'corporate' ? <AsyncSelect label={t('cn.order.corporate')} value={corporate} onChange={setCorporate} loader={corporateLoader} minChars={1} required /> : null}
                            {type === 'home_collection' ? (
                                <>
                                    <Textarea label={t('apt.field.address')} value={address} onChange={(e) => setAddress(e.target.value)} rows={2} required error={errors.address} data-testid="quick-book-address" />
                                    <div className="grid grid-cols-2 gap-3">
                                        <Input label={t('patient.city')} value={city} onChange={(e) => setCity(e.target.value)} />
                                        <MoneyInput label={t('apt.field.charge')} value={charge} onChange={setCharge} />
                                    </div>
                                </>
                            ) : null}
                        </div>
                    </section>

                    </div>

                    {/* 3. when: beside the patient on a computer, below on a phone */}
                    <section aria-label={t('apt.quick.when')} ref={slotRef} className="min-w-0 md:col-start-2 md:row-span-2 md:row-start-1 md:border-s md:border-line md:ps-8 xl:ps-10">
                        <div className="mb-5 flex flex-col gap-4">
                            <DateField label={t('apt.field.date')} value={date} onChange={(v) => { dateChosen.current = true; setDate(v); setSlotStart(''); }} min={today()} error={errors.date} data-testid="quick-book-date" />
                            <DayStrip value={date} onChange={(d) => { dateChosen.current = true; setDate(d); setSlotStart(''); }} />
                        </div>
                        <SlotPicker label={t('apt.field.slot')} slots={day?.slots ?? []} value={slotStart} onChange={setSlotStart} allowFull={canOverride} closed={day?.closed} loading={loadingSlots} />
                        {errors.slot_start ? <p role="alert" className="mt-1 text-xs text-danger">{errors.slot_start}</p> : null}
                        {nextFree.length > 0 ? (
                            <div className="mt-2 flex flex-wrap items-center gap-1.5 text-[13px] text-ink-2">
                                {t('apt.nextFree')}
                                {nextFree.map((n) => <Button key={`${n.date}${n.start}`} size="sm" onClick={() => { setDate(n.date); setSlotStart(n.start); }}>{dayLabel(n.date)} {n.start}</Button>)}
                            </div>
                        ) : null}
                        {day?.daily ? <p className="mt-2 text-xs text-ink-3">{t('apt.routeDay', { booked: day.daily.booked, capacity: day.daily.capacity })}</p> : null}
                    </section>

                    <div className="flex min-w-0 flex-col gap-6">
                    {/* 4. tests, optional */}
                    <section aria-label={t('apt.quick.tests')}>
                        <button type="button" onClick={() => setTests((v) => !v)} aria-expanded={tests || basket.length > 0} className="flex w-full items-center justify-between text-start text-[14px] font-semibold text-ink" data-testid="quick-book-tests-toggle">
                            <span>{t('apt.quick.tests')} <span className="font-normal text-ink-3">({t('apt.optional')})</span></span>
                            <Badge tone={basket.length ? 'accent' : 'neutral'}>{basket.length ? t('apt.testsCount', { n: basket.length }) : t('apt.none')}</Badge>
                        </button>
                        {basket.length > 0 ? (
                            <ul className="mt-2 flex flex-col gap-1.5" data-testid="quick-book-basket">
                                {basket.map((i) => (
                                    <li key={key(i)} className="flex items-center gap-2 rounded-lg bg-surface-2 px-3 py-2 text-[13px]">
                                        <span className="min-w-0 flex-1 truncate">{i.name}</span>
                                        <RepeatBadge item={repeat[key(i)]} onView={setViewTest} />
                                        <span className="tabular-nums text-ink-2">{money(i.price)}</span>
                                        <button type="button" aria-label={t('apt.remove')} onClick={() => setBasket((b) => b.filter((x) => key(x) !== key(i)))} className="rounded-full p-1 text-ink-3 hover:bg-hover"><X className="size-3.5" aria-hidden /></button>
                                    </li>
                                ))}
                                <li className="flex justify-between px-3 text-[13px] font-medium text-ink"><span>{t('apt.estimate')}</span><span className="tabular-nums">{money(estimate)}</span></li>
                            </ul>
                        ) : null}
                        {tests || basket.length > 0 ? (
                            <div className="mt-3">
                                <TestPicker selected={selectedKeys} onAdd={(i) => setBasket((b) => (b.some((x) => key(x) === key(i)) ? b : [...b, i]))} priceListId={null} patientSex={patient?.sex ?? fresh?.sex ?? null} userId={userId} />
                            </div>
                        ) : null}
                    </section>

                    {/* 5. extras */}
                    <details className="rounded-xl bg-surface-2 px-3 py-2" data-testid="quick-book-more">
                        <summary className="cursor-pointer text-[14px] font-medium text-ink">{t('apt.quick.more')}</summary>
                        <div className="mt-3 grid gap-3 pb-1">
                            <Select label={t('apt.field.source')} value={source} onChange={(e) => setSource(e.target.value)} options={APT_SOURCES.filter((s) => s !== 'web_link' && s !== 'portal').map((s) => ({ value: s, label: aptSource(s) }))} />
                            <AsyncSelect label={t('cn.order.referrer')} value={referrer} onChange={setReferrer} loader={referrerLoader} placeholder={t('cn.order.referrerPh')} minChars={1} />
                            <Textarea label={t('apt.field.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} rows={2} />
                            <div className="grid grid-cols-2 gap-3">
                                <MoneyInput label={t('apt.field.advance')} value={advance} onChange={setAdvance} hint={t('apt.field.advanceHint')} />
                                <Select label={t('cn.pay.method')} value={advanceMethod} onChange={(e) => setAdvanceMethod(e.target.value)} options={['cash', 'card', 'bank_transfer', 'wallet', 'online'].map((m) => ({ value: m, label: m.replace('_', ' ') }))} />
                            </div>
                        </div>
                    </details>
                    <p className="text-xs text-ink-3" lang={locale}>{t('apt.quick.sendNote')}</p>
                    </div>
                </div>
            </Sheet>
            <FamilyMemberSheet
                anchor={familyAnchor}
                onClose={() => setFamilyAnchor(null)}
                onCreated={(m) => {
                    setFamilyAnchor(null);
                    choosePatient({ id: m.id, name: m.name, mrn: '', sex: null, dob: null, dob_is_estimated: false, household_id: null, relation: null, is_guardian: false, last_visit_at: null, visit_count: 0, balance_due: '0', phone_hint: familyAnchor?.phone_hint ?? null, is_vip: false, is_infectious_risk: false, is_pregnant: false, alert_note: null, matched: true });
                }}
            />
            {patient ? <PreviousResultSheet patientId={patient.id} test={viewTest} onClose={() => setViewTest(null)} /> : null}
        </>
    );
}
