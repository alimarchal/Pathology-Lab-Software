import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { AlertTriangle, Check, ChevronDown, ChevronUp, Lock, Plus, Tag, Trash2, Unlock, UserRound, UsersRound, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Checkbox, Input, Select, Textarea, useToast } from '@/components/ui';
import {
    AsyncSelect, DateField, endpointLoader, FormAlert, MoneyInput, PatientQuickCreateSheet, PhoneInput, TimeField, toOption, type AsyncOption,
} from '@/components/form';
import { TestPicker } from '@/components/counter/TestPicker';
import { rememberPatient } from '@/lib/recentPatients';
import { StepBar, type OrderStep } from '@/components/counter/StepBar';
import { FamilyMemberSheet } from '@/components/counter/FamilyMemberSheet';
import { PatientFinder } from '@/components/counter/PatientFinder';
import { PreviousResultSheet, RepeatBadge, useRepeatCheck } from '@/components/counter/RepeatBadge';
import { FlagBadges, PrintDocs } from '@/components/counter/CounterBits';
import { OpenShiftSheet, useCurrentShift } from '@/components/counter/ShiftBits';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { ageLabel, methodLabel, priorityLabel, reasonText, useMoney } from '@/lib/counter';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';
import type { FamilyPayload, PatientCard, RepeatTest } from '@/types/household';
import { OrderInsurancePanel, NO_INSURANCE, type InsSel } from '@/components/insurance/OrderInsurancePanel';
import { PAYMENT_METHODS, type CatalogItem, type PatientDetail, type PatientSummary, type Quote } from '@/types/counter';

interface PayRow {
    method: string;
    amount: string;
    reference: string;
}

interface Created {
    order: { id: string; order_no: string };
    invoice: { id: string; invoice_no: string; total: string; amount_paid: string; balance: string; status: string };
    samples: Array<{ id: string; barcode: string; status: string }>;
    pending_approvals: Array<{ id: string; kind: string }>;
    warnings: string[];
}

/** One basket line as the API wants it; a typed price (and the "save as test price" tick) only travels for tests that have none. */
function itemBody(i: CatalogItem, prices: Record<string, { price: string; save: boolean }>): Record<string, unknown> {
    const typed = i.price_needed ? prices[`${i.type}:${i.id}`] : undefined;
    return typed && Number(typed.price) > 0 ? { type: i.type, id: i.id, price: Number(typed.price), save_as_price: typed.save } : { type: i.type, id: i.id };
}

const referrerLoader = endpointLoader<{ id: string; name: string; type?: string; code?: string }>('/lab/referrers/search', (r) => ({ value: r.id, label: r.name, description: [r.code, r.type].filter(Boolean).join(' · ') }));
const centreLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/collection-centres/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const corporateLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/corporate-clients/search', (r) => ({ value: r.id, label: r.name, description: r.code }));

async function loadOption(url: string, id: string, describe?: (r: { name: string; code?: string }) => string | undefined): Promise<AsyncOption | null> {
    try {
        const r = await api.get<{ data: Array<{ id: string; name: string; code?: string }> }>(url, { id });
        const row = r.data[0];
        return row ? { value: row.id, label: row.name, description: describe?.(row) ?? row.code } : null;
    } catch {
        return null;
    }
}

export default function OrderCreate() {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const { can } = usePermission();
    const { props } = usePage<SharedProps>();
    const userId = props.auth?.user.id ?? 'anon';
    const discountLimit = props.auth?.limits.discount_limit_percent ?? null;
    const { shift, set: setShift } = useCurrentShift();

    const [patient, setPatient] = useState<AsyncOption | null>(null);
    const [info, setInfo] = useState<PatientDetail | null>(null);
    const [summary, setSummary] = useState<PatientSummary | null>(null);
    const [quickOpen, setQuickOpen] = useState(false);
    const [family, setFamily] = useState<FamilyPayload | null>(null);
    const [familyAnchor, setFamilyAnchor] = useState<Pick<PatientCard, 'id' | 'name' | 'phone_hint'> | null>(null);
    const [viewTest, setViewTest] = useState<RepeatTest | null>(null);
    const [repeatNote, setRepeatNote] = useState('');
    const [basket, setBasket] = useState<CatalogItem[]>([]);
    // typed prices of tests that have none (orders.price_override), keyed `test:id`
    const [prices, setPrices] = useState<Record<string, { price: string; save: boolean }>>({});
    const [referrer, setReferrer] = useState<AsyncOption | null>(null);
    const [centre, setCentre] = useState<AsyncOption | null>(null);
    const [corporate, setCorporate] = useState<AsyncOption | null>(null);
    const [priority, setPriority] = useState('routine');
    const [notes, setNotes] = useState('');
    const [more, setMore] = useState(false);
    const [home, setHome] = useState(false);
    const [hc, setHc] = useState({ address: '', date: '', slot_start: '', slot_end: '', phone: '', charge: '', notes: '' });
    const [discOpen, setDiscOpen] = useState(false);
    const [coupon, setCoupon] = useState('');
    const [appliedCoupon, setAppliedCoupon] = useState('');
    const [couponError, setCouponError] = useState<string | null>(null);
    const [disc, setDisc] = useState({ mode: 'percent', value: '', reason: '' });
    const [quote, setQuote] = useState<Quote | null>(null);
    const [ins, setIns] = useState<InsSel>(NO_INSURANCE); // optional Insurance module: bill the order to the patient's coverage
    const [pay, setPay] = useState<PayRow[]>([{ method: 'cash', amount: '', reference: '' }]);
    const [payTouched, setPayTouched] = useState(false);
    const [payLater, setPayLater] = useState(false);
    const [collectNow, setCollectNow] = useState(false);
    const [busy, setBusy] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [shiftSheet, setShiftSheet] = useState(false);
    const [created, setCreated] = useState<Created | null>(null);
    const pendingSubmit = useRef(false);
    const patientBox = useRef<HTMLDivElement>(null);

    // deep link from the global patient search (Ctrl+Enter on a hit): /orders/create?patient=<id>
    useEffect(() => {
        const id = new URLSearchParams(window.location.search).get('patient');
        if (!id || !/^[0-9a-f-]{36}$/i.test(id)) return;
        api.get<{ patient?: PatientDetail }>(`/lab/patients/${id}`)
            .then((d) => d.patient && void choosePatient({ value: d.patient.id, label: d.patient.name, description: d.patient.mrn }))
            .catch(() => undefined);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const localTotal = basket.reduce((s, i) => s + (i.price_needed ? Number(prices[`${i.type}:${i.id}`]?.price) || 0 : Number(i.price)), 0);
    const total = quote ? Number(quote.insurance && quote.patient_total ? quote.patient_total : quote.total) : localTotal; // insured orders: the patient pays only their share
    const paid = payLater ? 0 : pay.reduce((s, p) => s + (Number(p.amount) || 0), 0);
    const due = Math.max(0, total - paid);
    const overpay = paid > total + 0.004;
    const needsCashShift = !payLater && pay.some((p) => p.method === 'cash' && Number(p.amount) > 0) && !shift;
    const sex = info?.sex ?? null;

    // ---- patient selection: details, balance, prefill of the last referrer / centre ----
    const choosePatient = useCallback(async (opt: AsyncOption | null) => {
        setPatient(opt);
        setIns(NO_INSURANCE);
        setInfo(null);
        setSummary(null);
        setFamily(null);
        setRepeatNote('');
        if (!opt) return;
        rememberPatient({ id: opt.value, name: opt.label, mrn: opt.description?.split(' · ')[0] });
        // keyboard flow: the next thing a receptionist does is search a test
        window.setTimeout(() => document.querySelector<HTMLInputElement>('[data-testid=test-search]')?.focus(), 30);
        try {
            const [d, s, fam, last] = await Promise.all([
                api.get<{ patient?: PatientDetail }>(`/lab/patients/${opt.value}`),
                api.get<{ data: PatientSummary }>(`/lab/patients/${opt.value}/summary`),
                api.get<{ data: FamilyPayload }>(`/lab/patients/${opt.value}/family`).catch(() => null),
                api.get<{ orders: { data: Array<{ referrer_id: string | null; collection_centre_id: string | null; corporate_client_id: string | null }> } }>('/lab/orders', { 'filter[patient_id]': opt.value, per_page: 1 }).catch(() => null),
            ]);
            setInfo(d.patient ?? null);
            setSummary(s.data);
            setFamily(fam?.data ?? null);
            const prev = last?.orders.data[0];
            if (prev) {
                if (prev.referrer_id && can('referrers.view')) void loadOption('/lab/referrers/search', prev.referrer_id).then((o) => o && setReferrer((cur) => cur ?? o));
                if (prev.collection_centre_id && can('collection_centres.view')) void loadOption('/lab/collection-centres/search', prev.collection_centre_id).then((o) => { if (o) { setCentre((cur) => cur ?? o); setMore(true); } });
                if (prev.corporate_client_id && can('corporate_clients.view')) void loadOption('/lab/corporate-clients/search', prev.corporate_client_id).then((o) => { if (o) { setCorporate((cur) => cur ?? o); setMore(true); } });
            }
        } catch {
            toast.error(t('common.loadError'));
        }
    }, [t, toast, can]);

    useEffect(() => {
        const id = new URLSearchParams(window.location.search).get('patient');
        if (id) {
            api.get<{ patient?: PatientDetail }>(`/lab/patients/${id}`).then((r) => {
                if (r.patient) void choosePatient(toOption(r.patient));
            }).catch(() => undefined);
        } else patientBox.current?.querySelector<HTMLInputElement>('input')?.focus();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // ---- server quote (prices, coupon effect, approval need) ----
    const body = useMemo(() => {
        const b: Record<string, unknown> = {
            patient_id: patient?.value, items: basket.map((i) => itemBody(i, prices)), priority,
            referrer_id: referrer?.value ?? null, corporate_client_id: corporate?.value ?? null, collection_centre_id: centre?.value ?? null,
        };
        if (notes.trim()) b.clinical_notes = notes.trim();
        if (ins.on && ins.coverage) b.insurance = { patient_coverage_id: ins.coverage, preauth_id: ins.preauth || null };
        if (disc.value && Number(disc.value) > 0 && disc.reason.trim().length >= 3) b.discount = { mode: disc.mode, value: Number(disc.value), reason: disc.reason.trim() };
        if (home && hc.address.trim() && hc.date) {
            b.home_collection = { address: hc.address.trim(), scheduled_date: hc.date, slot_start: hc.slot_start || null, slot_end: hc.slot_end || null, contact_phone: hc.phone || null, visit_charge: hc.charge ? Number(hc.charge) : 0, notes: hc.notes || null };
        }
        return b;
    }, [patient, basket, prices, priority, referrer, corporate, centre, notes, disc, home, hc, ins]);

    useEffect(() => {
        if (!patient || basket.length === 0) {
            setQuote(null);
            return;
        }
        const ac = new AbortController();
        const timer = window.setTimeout(async () => {
            const run = (withCoupon: boolean) => api.post<{ data: Quote }>('/lab/orders/quote', withCoupon && appliedCoupon ? { ...body, coupon_code: appliedCoupon } : body, ac.signal);
            try {
                setQuote((await run(true)).data);
                setCouponError(null);
            } catch (e) {
                if (ac.signal.aborted) return;
                if (e instanceof HttpError && e.reason?.startsWith('coupon_')) {
                    setCouponError(reasonText(e.reason, e.message));
                    try {
                        setQuote((await run(false)).data);
                    } catch {
                        setQuote(null);
                    }
                } else setQuote(null);
            }
        }, 300);
        return () => {
            window.clearTimeout(timer);
            ac.abort();
        };
    }, [body, appliedCoupon, patient, basket.length]);

    // pay the whole amount by default until the cashier edits it
    useEffect(() => {
        if (payTouched || payLater) return;
        setPay((rows) => (rows.length === 1 ? [{ ...rows[0]!, amount: total > 0 ? total.toFixed(2) : '' }] : rows));
    }, [total, payTouched, payLater]);

    const repeat = useRepeatCheck(patient?.value ?? null, basket);
    const warned = Object.values(repeat).some((r) => r.status === 'open_today' || r.status === 'within_window');
    const addItem = (i: CatalogItem) => setBasket((b) => (b.some((x) => x.type === i.type && x.id === i.id) ? b : [...b, i]));
    const selectedKeys = useMemo(() => new Set(basket.map((i) => `${i.type}:${i.id}`)), [basket]);
    // tests with no price: a holder of orders.price_override types one, everybody else cannot order them
    const canPrice = can('orders.price_override');
    const canSavePrice = can('price_lists.manage');
    const unresolved = basket.filter((i) => i.price_needed && !(canPrice && Number(prices[`${i.type}:${i.id}`]?.price) > 0));

    const submit = useCallback(async () => {
        if (busy || !patient || basket.length === 0 || unresolved.length > 0) return;
        if (needsCashShift && can('shifts.open')) {
            pendingSubmit.current = true;
            setShiftSheet(true);
            return;
        }
        setBusy(true);
        setFormError(null);
        setFieldErrors({});
        const payments = payLater ? [] : pay.filter((p) => Number(p.amount) > 0).map((p) => ({ method: p.method, amount: Number(p.amount), reference: p.reference || null }));
        try {
            const res = await api.post<{ message: string; data: Created }>('/lab/orders', { ...body, repeat_note: warned && repeatNote.trim() ? repeatNote.trim() : undefined, collect_now: collectNow, coupon_code: appliedCoupon && !couponError ? appliedCoupon : undefined, payments });
            setCreated(res.data);
            toast.success(t('cn.order.created', { no: res.data.order.order_no }));
        } catch (e) {
            if (e instanceof HttpError) {
                if (e.reason === 'shift_required' && can('shifts.open')) {
                    pendingSubmit.current = true;
                    setShiftSheet(true);
                } else if (e.status === 422 && Object.keys(e.errors).length) {
                    setFieldErrors(e.firstErrors);
                    setFormError(e.message);
                } else setFormError(reasonText(e.reason, e.message));
            } else setFormError(t('common.error'));
        } finally {
            setBusy(false);
        }
    }, [busy, patient, basket.length, unresolved.length, needsCashShift, can, payLater, pay, body, collectNow, appliedCoupon, couponError, warned, repeatNote, toast, t]);

    // the shift sheet resumes the submit after React re-rendered with the new shift: always call the latest closure
    const submitRef = useRef(submit);
    submitRef.current = submit;

    useEffect(() => {
        if (quote?.discount_needs_approval && !payTouched) setPayLater(true);
    }, [quote?.discount_needs_approval, payTouched]);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && !created) {
                e.preventDefault();
                void submit();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [submit, created]);

    const reset = () => {
        setCreated(null);
        setPatient(null);
        setIns(NO_INSURANCE);
        setInfo(null);
        setSummary(null);
        setFamily(null);
        setRepeatNote('');
        setBasket([]);
        setPrices({});
        setReferrer(null);
        setCentre(null);
        setCorporate(null);
        setNotes('');
        setCoupon('');
        setAppliedCoupon('');
        setDisc({ mode: 'percent', value: '', reason: '' });
        setDiscOpen(false);
        setPay([{ method: 'cash', amount: '', reference: '' }]);
        setPayTouched(false);
        setPayLater(false);
        setCollectNow(false);
        setHome(false);
        setQuote(null);
        window.setTimeout(() => patientBox.current?.querySelector<HTMLInputElement>('input')?.focus(), 50);
        setViewTest(null);
    };

    const step: OrderStep = !patient ? 1 : basket.length === 0 ? 2 : 3;

    if (created) return <Done created={created} reset={reset} patientName={patient?.label ?? ''} />;

    const errFor = (k: string) => fieldErrors[k];
    const lines = quote?.lines ?? basket.map((i) => ({ type: i.type, id: i.id, code: i.code, name: i.name, price: i.price, includes: i.includes }));

    return (
        <AppLayout title={t('nav.i.new_order')} wide>
            <div className="mb-5"><StepBar step={step} /></div>
            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_21rem] xl:grid-cols-[minmax(0,1fr)_28rem]">
                {/* ============ left: patient, tests, details ============ */}
                <div className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5">
                        <div ref={patientBox}>
                            {patient ? (
                                <div className="flex flex-wrap items-start justify-between gap-3" data-testid="patient-card">
                                    <div className="flex min-w-0 items-start gap-3">
                                        <span className="grid size-11 shrink-0 place-items-center rounded-full bg-accent-soft text-accent"><UserRound className="size-5" aria-hidden /></span>
                                        <div className="min-w-0">
                                            <p className="truncate text-[17px] font-semibold text-ink">{patient.label}</p>
                                            <p className="text-[14px] text-ink-3">
                                                <span className="ltr-iso">{info?.mrn}</span>{info ? ` · ${info.sex ? t(`patient.${info.sex}`) : ''} · ${ageLabel(info.dob)}` : ''}{info?.dob ? <span> · {t('ux.banner.dob')} <span className="ltr-iso">{formatDate(info.dob)}</span></span> : null}
                                            </p>
                                            <div className="mt-1.5 flex flex-wrap gap-1.5">
                                                <FlagBadges vip={info?.is_vip} infectious={info?.is_infectious_risk} pregnant={info?.is_pregnant} />
                                                {summary && Number(summary.balance_due) > 0 ? <Badge tone="danger">{t('cn.order.balanceDue', { amount: money(summary.balance_due) })}</Badge> : null}
                                            </div>
                                            {info?.alert_note ? <p className="mt-2 flex items-center gap-1.5 text-[13px] text-warning"><AlertTriangle className="size-4" aria-hidden />{info.alert_note}</p> : null}
                                        </div>
                                    </div>
                                    <Button size="sm" onClick={() => void choosePatient(null)}>{t('cn.order.changePatient')}</Button>
                                </div>
                            ) : null}
                            {patient && family && family.members.length > 1 ? (
                                <div className="mt-4 border-t border-line pt-3" data-testid="family-strip">
                                    <p className="mb-2 flex items-center gap-1.5 text-xs font-medium text-ink-3"><UsersRound className="size-4" aria-hidden />{t('hh.find.family', { phone: family.household?.phone_hint ?? '' })}</p>
                                    <ul className="flex flex-wrap gap-2">
                                        {family.members.filter((m) => m.id !== patient.value).map((m) => (
                                            <li key={m.id}>
                                                <button type="button" onClick={() => void choosePatient({ value: m.id, label: m.name, description: m.mrn })} className="inline-flex h-9 items-center gap-2 rounded-full bg-surface-2 px-3 text-[13px] text-ink ring-1 ring-line hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent">
                                                    {m.name}
                                                    {m.relation ? <span className="text-xs text-ink-3">{t(`hh.rel.${m.relation}` as MessageKey)}</span> : null}
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            ) : null}
                            {patient && can('patients.create') ? (
                                <div className="mt-3"><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setFamilyAnchor({ id: patient.value, name: patient.label, phone_hint: family?.household?.phone_hint ?? null })} data-testid="add-family-selected">{t('hh.find.addFamily')}</Button></div>
                            ) : null}
                            {!patient ? (
                                <PatientFinder
                                    autoFocus
                                    onSelect={(c) => void choosePatient({ value: c.id, label: c.name, description: [c.mrn, c.sex].filter(Boolean).join(' · ') })}
                                    onAddFamily={(c) => setFamilyAnchor({ id: c.id, name: c.name, phone_hint: c.phone_hint })}
                                    onNewPatient={can('patients.create') ? () => setQuickOpen(true) : undefined}
                                    onPickRecent={(r) => void choosePatient({ value: r.id, label: r.name, description: r.mrn })}
                                />
                            ) : null}
                        </div>
                    </Card>

                    {!patient ? (
                        <p className="rounded-2xl bg-surface-2 px-5 py-4 text-[14px] text-ink-2" data-testid="tests-locked">{t('ux.tests.locked')}</p>
                    ) : null}

                    {patient ? <Card className="p-5">
                        <h2 className="mb-3 text-[15px] font-semibold text-ink">{t('cn.order.tests')}</h2>
                        <TestPicker selected={selectedKeys} onAdd={addItem} priceListId={quote?.price_list_id ?? null} patientSex={sex} userId={userId} />
                    </Card> : null}

                    {patient ? <Card className="p-5">
                        <div className="grid gap-4 sm:grid-cols-2">
                            {can('referrers.view') ? <AsyncSelect label={t('cn.order.referrer')} value={referrer} onChange={setReferrer} loader={referrerLoader} placeholder={t('cn.order.referrerPh')} minChars={1} error={errFor('referrer_id')} /> : null}
                            <Select label={t('cn.order.priority')} value={priority} onChange={(e) => setPriority(e.target.value)} options={(['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: priorityLabel(p) }))} />
                        </div>
                        <button type="button" aria-expanded={more} onClick={() => setMore((m) => !m)} className="mt-4 inline-flex items-center gap-1.5 text-[14px] font-medium text-accent">
                            {more ? <ChevronUp className="size-4" aria-hidden /> : <ChevronDown className="size-4" aria-hidden />}
                            {t('cn.order.moreOptions')}
                        </button>
                        {more ? (
                            <div className="mt-4 flex flex-col gap-4">
                                {can('collection_centres.view') || can('corporate_clients.view') ? <div className="grid gap-4 sm:grid-cols-2">
                                    {can('collection_centres.view') ? <AsyncSelect label={t('cn.order.centre')} value={centre} onChange={setCentre} loader={centreLoader} minChars={1} error={errFor('collection_centre_id')} /> : null}
                                    {can('corporate_clients.view') ? <AsyncSelect label={t('cn.order.corporate')} value={corporate} onChange={setCorporate} loader={corporateLoader} minChars={1} error={errFor('corporate_client_id')} /> : null}
                                </div> : null}
                                <Textarea label={t('cn.order.notes')} rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} error={errFor('clinical_notes')} />
                                {can('home_collections.create') ? <Checkbox label={t('cn.order.home')} checked={home} onChange={(e) => setHome(e.target.checked)} /> : null}
                                {home && can('home_collections.create') ? (
                                    <div className="grid gap-4 rounded-xl bg-surface-2 p-4 sm:grid-cols-2" data-testid="home-collection">
                                        <div className="sm:col-span-2"><Textarea label={t('cn.order.hcAddress')} rows={2} value={hc.address} onChange={(e) => setHc({ ...hc, address: e.target.value })} error={errFor('home_collection.address')} required /></div>
                                        <DateField label={t('cn.order.hcDate')} value={hc.date} onChange={(v) => setHc({ ...hc, date: v })} min={new Date().toISOString().slice(0, 10)} error={errFor('home_collection.scheduled_date')} required />
                                        <PhoneInput label={t('cn.order.hcPhone')} value={hc.phone} onChange={(v) => setHc({ ...hc, phone: v })} />
                                        <TimeField label={t('cn.order.hcFrom')} value={hc.slot_start} onChange={(v) => setHc({ ...hc, slot_start: v })} />
                                        <TimeField label={t('cn.order.hcTo')} value={hc.slot_end} onChange={(v) => setHc({ ...hc, slot_end: v })} />
                                        <MoneyInput label={t('cn.order.hcCharge')} value={hc.charge} onChange={(v) => setHc({ ...hc, charge: v })} />
                                    </div>
                                ) : null}
                            </div>
                        ) : null}
                    </Card> : null}
                </div>

                {/* ============ right: basket, discount, payment, confirm ============ */}
                <Card className="flex min-w-0 flex-col lg:sticky lg:top-[4.5rem] lg:max-h-[calc(100dvh-5.5rem)]" data-testid="order-summary">
                    <div className="flex-1 overflow-y-auto p-5">
                        <div className="mb-3 flex items-center justify-between gap-2">
                            <h2 className="text-[15px] font-semibold text-ink">{t('cn.order.basket')} <span className="text-ink-3">({basket.length})</span></h2>
                            {can('shifts.open') ? (
                                shift ? (
                                    <Badge tone="success" dot>{t('cn.shift.openSince', { time: formatDate(shift.opened_at, true) })}</Badge>
                                ) : (
                                    <Button size="sm" icon={<Unlock className="size-4" aria-hidden />} onClick={() => setShiftSheet(true)}>{t('cn.shift.open')}</Button>
                                )
                            ) : null}
                        </div>
                        {basket.length === 0 ? (
                            <p className="rounded-xl bg-surface-2 px-4 py-6 text-center text-[14px] text-ink-2" data-testid="basket-empty">{t('cn.order.basketEmpty')}</p>
                        ) : (
                            <ul className="flex flex-col" data-testid="basket">
                                {basket.map((i) => {
                                    const line = lines.find((l) => l.type === i.type && l.id === i.id);
                                    return (
                                        <li key={`${i.type}:${i.id}`} className="border-b border-line py-2 last:border-0">
                                            <div className="flex items-center gap-2">
                                                <span className="min-w-0 flex-1">
                                                    <span className="block truncate text-[14px] text-ink">{i.name}</span>
                                                    <span className="ltr-iso block text-xs text-ink-3">{i.code}{i.type === 'package' ? ` · ${t('cn.picker.package')}` : ''}</span>
                                                </span>
                                                {i.price_needed && !(Number(prices[`${i.type}:${i.id}`]?.price) > 0) ? (
                                                    <Badge tone="warning" data-testid="line-price-needed">{t('qa.price.needed')}</Badge>
                                                ) : <span className="text-[14px] tabular-nums text-ink">{money(line?.price ?? (i.price_needed ? prices[`${i.type}:${i.id}`]?.price : i.price) ?? '0')}</span>}
                                                <button type="button" aria-label={t('cn.order.remove', { name: i.name })} onClick={() => { setBasket((b) => b.filter((x) => !(x.type === i.type && x.id === i.id))); setPrices(({ [`${i.type}:${i.id}`]: _drop, ...rest }) => rest); }} className="grid size-8 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-danger">
                                                    <Trash2 className="size-4" aria-hidden />
                                                </button>
                                            </div>
                                            {i.price_needed ? (
                                                canPrice ? (
                                                    <div className="mt-2 flex flex-col gap-2 rounded-xl bg-warning-soft p-3" data-testid="price-override">
                                                        <MoneyInput
                                                            label={t('qa.price.enter')} autoFocus data-testid="price-override-input" currency={props.auth?.company?.currency ?? 'PKR'}
                                                            value={prices[`${i.type}:${i.id}`]?.price ?? ''}
                                                            onChange={(v) => setPrices((p) => ({ ...p, [`${i.type}:${i.id}`]: { price: v, save: p[`${i.type}:${i.id}`]?.save ?? false } }))}
                                                        />
                                                        <p className="text-[13px] text-ink-2">{t('qa.price.enterHint')}</p>
                                                        {canSavePrice ? (
                                                            <Checkbox label={t('qa.price.save')} checked={prices[`${i.type}:${i.id}`]?.save ?? false} data-testid="price-override-save"
                                                                onChange={(e) => setPrices((p) => ({ ...p, [`${i.type}:${i.id}`]: { price: p[`${i.type}:${i.id}`]?.price ?? '', save: e.target.checked } }))} />
                                                        ) : null}
                                                    </div>
                                                ) : <p role="alert" className="mt-1 text-[13px] text-warning" data-testid="price-needed-note">{t('qa.price.neededNoRight')}</p>
                                            ) : null}
                                            <RepeatBadge item={repeat[`${i.type}:${i.id}`]} onView={setViewTest} />
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                        {quote?.warnings.map((w) => <p key={w} className="mt-2 text-[13px] text-warning">{w}</p>)}
                        {warned ? (
                            <div className="mt-3" data-testid="repeat-reason"><Input label={t('hh.rep.reason')} hint={t('hh.rep.reasonHint')} value={repeatNote} maxLength={255} onChange={(e) => setRepeatNote(e.target.value)} /></div>
                        ) : null}

                        {patient && basket.length > 0 ? <OrderInsurancePanel key={patient.value} patientId={patient.value} value={ins} onChange={setIns} quote={quote?.insurance} /> : null}
                        {/* progressive disclosure: discount and payment only matter once there is something to pay for */}
                        {basket.length > 0 ? <>
                        <button type="button" aria-expanded={discOpen} onClick={() => setDiscOpen((o) => !o)} className="mt-4 inline-flex items-center gap-1.5 text-[14px] font-medium text-accent">
                            <Tag className="size-4" aria-hidden />
                            {t('cn.disc.toggle')}
                        </button>
                        {discOpen ? (
                            <div className="mt-3 flex flex-col gap-3 rounded-xl bg-surface-2 p-4" data-testid="discount-panel">
                                {can('coupons.redeem') ? <div className="flex items-end gap-2">
                                    <div className="min-w-0 flex-1"><Input label={t('cn.disc.coupon')} dir="ltr" value={coupon} onChange={(e) => setCoupon(e.target.value.toUpperCase())} aria-invalid={couponError ? true : undefined} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); setAppliedCoupon(coupon.trim()); } }} /></div>
                                    <Button onClick={() => setAppliedCoupon(coupon.trim())} disabled={!coupon.trim()}>{t('cn.disc.apply')}</Button>
                                </div> : null}
                                {couponError ? <p role="alert" className="text-[13px] text-danger">{couponError}</p> : null}
                                {appliedCoupon && !couponError && quote && Number(quote.coupon_discount) > 0 ? (
                                    <p className="flex items-center gap-1.5 text-[13px] text-success"><Check className="size-4" aria-hidden />{t('cn.disc.couponApplied', { code: appliedCoupon, amount: money(quote.coupon_discount) })}
                                        <button type="button" className="ms-auto text-ink-3 hover:text-danger" aria-label={t('cn.disc.removeCoupon')} onClick={() => { setAppliedCoupon(''); setCoupon(''); setCouponError(null); }}><X className="size-4" aria-hidden /></button>
                                    </p>
                                ) : null}
                                <div className="grid grid-cols-[7rem_minmax(0,1fr)] gap-2">
                                    <Select label={t('cn.disc.mode')} value={disc.mode} onChange={(e) => setDisc({ ...disc, mode: e.target.value })} options={[{ value: 'percent', label: '%' }, { value: 'amount', label: t('cn.disc.amount') }]} />
                                    <Input label={t('cn.disc.value')} inputMode="decimal" dir="ltr" value={disc.value} onChange={(e) => setDisc({ ...disc, value: e.target.value.replace(/[^\d.]/g, '') })} error={errFor('discount.value')} />
                                </div>
                                <Input label={t('cn.disc.reason')} value={disc.reason} onChange={(e) => setDisc({ ...disc, reason: e.target.value })} error={errFor('discount.reason')} />
                                {can('discounts.approve') ? <p className="text-xs text-ink-3">{t('cn.disc.selfApprove')}</p> : discountLimit !== null ? <p className="text-xs text-ink-3">{t('cn.disc.limit', { pct: discountLimit })}</p> : null}
                                {quote?.discount_needs_approval ? <p role="status" className="rounded-lg bg-warning-soft px-3 py-2 text-[13px] text-warning" data-testid="needs-approval">{t('cn.disc.needsApproval')}</p> : null}
                            </div>
                        ) : null}

                        <dl className="mt-4 flex flex-col gap-1.5 text-[14px]" data-testid="totals">
                            <div className="flex justify-between"><dt className="text-ink-3">{t('cn.order.subtotal')}</dt><dd className="tabular-nums">{money(quote?.subtotal ?? localTotal)}</dd></div>
                            {quote && Number(quote.coupon_discount) > 0 ? <div className="flex justify-between"><dt className="text-ink-3">{t('cn.disc.coupon')}</dt><dd className="tabular-nums text-success">-{money(quote.coupon_discount)}</dd></div> : null}
                            {quote && Number(quote.manual_discount) > 0 ? <div className="flex justify-between"><dt className="text-ink-3">{t('cn.disc.manual')}</dt><dd className="tabular-nums text-success">-{money(quote.manual_discount)}</dd></div> : null}
                        </dl>

                        <fieldset className="mt-4 border-t border-line pt-4">
                            <legend className="sr-only">{t('cn.pay.section')}</legend>
                            <div className="mb-2 flex items-center justify-between gap-2">
                                <h3 className="text-[14px] font-semibold text-ink">{t('cn.pay.section')}</h3>
                                <label className="inline-flex cursor-pointer items-center gap-2 text-[13px] text-ink-2">
                                    <input type="checkbox" className="size-4 accent-[var(--accent)]" checked={payLater} onChange={(e) => setPayLater(e.target.checked)} data-testid="pay-later" />
                                    {t('cn.pay.later')}
                                </label>
                            </div>
                            {payLater ? null : (
                                <div className="flex flex-col gap-3">
                                    {pay.map((row, idx) => (
                                        <div key={idx} className="flex flex-col gap-2 rounded-xl bg-surface-2 p-3" data-testid="pay-row">
                                            <div className="grid grid-cols-3 gap-1.5" role="group" aria-label={t('cn.pay.method')}>
                                                {PAYMENT_METHODS.map((m) => (
                                                    <button key={m} type="button" aria-pressed={row.method === m} onClick={() => setPay(pay.map((r, i) => (i === idx ? { ...r, method: m } : r)))} className={cn('h-9 truncate rounded-lg px-2 text-[14px] font-medium', row.method === m ? 'bg-accent-solid text-white' : 'bg-surface text-ink-2 shadow-sm hover:text-ink')}>
                                                        {methodLabel(m)}
                                                    </button>
                                                ))}
                                            </div>
                                            <div className="flex items-end gap-2">
                                                <div className="min-w-0 flex-1">
                                                    <MoneyInput label={t('cn.pay.amount')} data-testid="pay-amount" value={row.amount} onChange={(v) => { setPayTouched(true); setPay(pay.map((r, i) => (i === idx ? { ...r, amount: v } : r))); }} error={idx === 0 ? errFor('payments.0.amount') : undefined} currency={props.auth?.company?.currency ?? 'PKR'} />
                                                </div>
                                                {pay.length > 1 ? <Button aria-label={t('cn.pay.removeRow')} onClick={() => setPay(pay.filter((_, i) => i !== idx))} icon={<X className="size-4" aria-hidden />} /> : null}
                                            </div>
                                            {row.method !== 'cash' ? <Input label={t('cn.pay.reference')} value={row.reference} onChange={(e) => setPay(pay.map((r, i) => (i === idx ? { ...r, reference: e.target.value } : r)))} /> : null}
                                        </div>
                                    ))}
                                    {pay.length < 6 ? <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => { setPayTouched(true); setPay([...pay, { method: 'card', amount: due > 0 ? due.toFixed(2) : '', reference: '' }]); }}>{t('cn.pay.split')}</Button> : null}
                                </div>
                            )}
                            {overpay ? <p role="alert" className="mt-2 text-[13px] text-danger">{t('cn.reason.overpayment')}</p> : null}
                            {needsCashShift ? <p className="mt-2 flex items-center gap-1.5 text-[13px] text-warning"><Lock className="size-4" aria-hidden />{t('cn.pay.shiftNeeded')}</p> : null}
                        </fieldset>
                        {can('samples.collect') ? <div className="mt-3"><Checkbox label={t('cn.order.collectNow')} checked={collectNow} onChange={(e) => setCollectNow(e.target.checked)} /></div> : null}
                        </> : null}
                        <div className="mt-3"><FormAlert message={formError} /></div>
                    </div>
                    <div className="sticky bottom-0 rounded-b-2xl border-t border-line bg-surface p-5">
                        {unresolved.length > 0 ? <p role="status" className="mb-3 rounded-lg bg-warning-soft px-3 py-2 text-[13px] text-warning" data-testid="price-blocked">{t(canPrice ? 'qa.price.blocked' : 'qa.price.blockedNoRight', { n: unresolved.length })}</p> : null}
                        <div className="mb-3 flex items-baseline justify-between">
                            <span className="text-[14px] font-medium text-ink-2">{t('cn.order.total')}</span>
                            <span className="text-2xl font-semibold tabular-nums text-ink" data-testid="grand-total">{money(total.toFixed(2))}</span>
                        </div>
                        <div className="mb-3 flex items-baseline justify-between text-[13px]">
                            <span className="text-ink-3">{t('cn.order.paidNow')}: <span className="tabular-nums text-ink-2">{money(paid.toFixed(2))}</span></span>
                            <span className={due > 0 ? 'text-warning' : 'text-success'} data-testid="due-left">{due > 0 ? t('cn.order.dueLeft', { amount: money(due.toFixed(2)) }) : t('cn.order.fullyPaid')}</span>
                        </div>
                        <Button variant="primary" size="lg" className="w-full" loading={busy} disabled={!patient || basket.length === 0 || overpay || unresolved.length > 0} onClick={() => void submit()} data-testid="confirm-order">
                            {t('cn.order.confirm')}
                        </Button>
                        <p className="mt-2 text-center text-xs text-ink-3">{t('cn.order.confirmKey')}</p>
                    </div>
                </Card>
            </div>

            <FamilyMemberSheet anchor={familyAnchor} onClose={() => setFamilyAnchor(null)} onCreated={(m) => void choosePatient({ value: m.id, label: m.name })} />
            {patient ? <PreviousResultSheet patientId={patient.value} test={viewTest} onClose={() => setViewTest(null)} /> : null}
            <PatientQuickCreateSheet open={quickOpen} onClose={() => setQuickOpen(false)} onCreated={(p) => void choosePatient(toOption(p))} />
            <OpenShiftSheet
                open={shiftSheet}
                onClose={() => { setShiftSheet(false); pendingSubmit.current = false; }}
                onOpened={(s) => {
                    setShift(s);
                    setShiftSheet(false);
                    if (pendingSubmit.current) {
                        pendingSubmit.current = false;
                        window.setTimeout(() => void submitRef.current(), 60);
                    }
                }}
            />
        </AppLayout>
    );
}

/** Success screen: the three prints, sample tubes, collect now, the promised report time. */
function Done({ created, reset, patientName }: { created: Created; reset: () => void; patientName: string }) {
    const { t } = useI18n();
    const money = useMoney();
    const toast = useToast();
    const { can } = usePermission();
    const [samples, setSamples] = useState(created.samples);
    const [ready, setReady] = useState<string | null>(null);
    const [collecting, setCollecting] = useState(false);

    useEffect(() => {
        api.get<{ items: Array<{ tat_due_at: string | null; parent_item_id: string | null }> }>(`/lab/orders/${created.order.id}`)
            .then((r) => {
                const times = r.items.map((i) => i.tat_due_at).filter((x): x is string => Boolean(x)).map((x) => new Date(x).getTime());
                if (times.length) setReady(new Date(Math.max(...times)).toISOString());
            })
            .catch(() => undefined);
        document.querySelector<HTMLAnchorElement>('[data-testid=print-receipt]')?.focus();
    }, [created.order.id]);

    const pending = samples.filter((s) => s.status === 'pending' || s.status === 'registered' || s.status === 'awaiting_collection');
    const collect = async () => {
        setCollecting(true);
        try {
            await Promise.all(pending.map((s) => api.post(`/lab/samples/${s.id}/collect`)));
            setSamples(samples.map((s) => ({ ...s, status: 'collected' })));
            toast.success(t('cn.done.collected'));
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setCollecting(false);
        }
    };

    const inv = created.invoice;
    return (
        <AppLayout title={t('nav.i.new_order')}>
            <div className="mx-auto flex max-w-3xl flex-col gap-5" data-testid="order-done">
                <Card className="p-6">
                    <div className="flex items-center gap-3">
                        <span className="grid size-12 place-items-center rounded-full bg-success-soft text-success"><Check className="size-6" aria-hidden /></span>
                        <div>
                            <h2 className="text-xl font-semibold text-ink">{t('cn.done.title', { no: created.order.order_no })}</h2>
                            <p className="text-[14px] text-ink-3">{patientName} · {t('cn.done.invoice')} <span className="ltr-iso">{inv.invoice_no}</span></p>
                        </div>
                    </div>
                    <dl className="mt-5 grid grid-cols-3 gap-4 text-[14px]">
                        <div><dt className="text-xs text-ink-3">{t('cn.order.total')}</dt><dd className="text-lg font-semibold tabular-nums">{money(inv.total)}</dd></div>
                        <div><dt className="text-xs text-ink-3">{t('cn.invoice.paid')}</dt><dd className="text-lg font-semibold tabular-nums text-success">{money(inv.amount_paid)}</dd></div>
                        <div><dt className="text-xs text-ink-3">{t('cn.invoice.balance')}</dt><dd className={`text-lg font-semibold tabular-nums ${Number(inv.balance) > 0 ? 'text-danger' : ''}`} data-testid="done-balance">{money(inv.balance)}</dd></div>
                    </dl>
                    {ready ? <p className="mt-4 rounded-xl bg-accent-soft px-4 py-2.5 text-[14px] text-accent" data-testid="ready-by">{t('cn.done.readyBy', { when: formatDate(ready, true) })}</p> : null}
                    {created.pending_approvals.length > 0 ? <p role="status" className="mt-3 rounded-xl bg-warning-soft px-4 py-2.5 text-[14px] text-warning">{t('cn.done.approvalOpen')}</p> : null}
                    {created.warnings.map((w) => <p key={w} className="mt-2 text-[13px] text-warning">{w}</p>)}
                </Card>

                <Card className="p-6">
                    <h3 className="mb-3 text-[15px] font-semibold">{t('cn.done.print')}</h3>
                    <PrintDocs invoiceId={inv.id} orderId={created.order.id} size="lg" primaryReceipt testIds />
                </Card>

                <Card className="p-6">
                    <div className="mb-3 flex items-center justify-between gap-3">
                        <h3 className="text-[15px] font-semibold">{t('cn.done.samples')}</h3>
                        {can('samples.collect') && pending.length > 0 ? <Button variant="primary" loading={collecting} onClick={() => void collect()} data-testid="collect-now">{t('cn.done.collectNow')}</Button> : null}
                    </div>
                    <ul className="flex flex-col gap-1.5">
                        {samples.map((s) => (
                            <li key={s.id} className="flex items-center justify-between rounded-lg bg-surface-2 px-3 py-2 text-[14px]">
                                <span className="ltr-iso font-mono">{s.barcode}</span>
                                <Badge tone={s.status === 'collected' ? 'success' : 'neutral'}>{s.status}</Badge>
                            </li>
                        ))}
                    </ul>
                </Card>

                <div className="flex flex-wrap gap-2">
                    <Button variant="primary" size="lg" onClick={reset} data-testid="another-order">{t('cn.done.another')}</Button>
                    <Link href={`/orders/${created.order.id}`} className="inline-flex h-11 items-center rounded-[10px] bg-surface px-5 text-[15px] font-medium shadow-sm hover:bg-hover">{t('cn.done.view')}</Link>
                    <Button size="lg" onClick={() => router.visit('/orders')}>{t('cn.done.orders')}</Button>
                </div>
            </div>
        </AppLayout>
    );
}

