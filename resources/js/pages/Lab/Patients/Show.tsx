import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, BellOff, CircleDollarSign, FileText, GitMerge, ListChecks, MessageCircle, Pencil, Plus, Receipt, UsersRound } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Checkbox, EmptyState, Select, Sheet, Switch, Tabs, useToast } from '@/components/ui';
import { AsyncSelect, FormAlert, patientLoader, useApiForm, type AsyncOption } from '@/components/form';
import { FlagBadges, KeyValue, SectionTitle } from '@/components/counter/CounterBits';
import { TrendsPanel } from '@/components/trends/TrendsPanel';
import { VitalsCard } from '@/components/trends/VitalsCard';
import { FamilyMemberSheet } from '@/components/counter/FamilyMemberSheet';
import { PatientCardBody } from '@/components/counter/PatientFinder';
import { useAgo } from '@/components/counter/RepeatBadge';
import { PrintButton, PrintHeader } from '@/components/print';
import { PatientCoverage } from '@/components/insurance/PatientCoverage';
import { Can, useFeature, usePermission } from '@/lib/permissions';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { ageLabel, useMoney } from '@/lib/counter';
import type { PatientDetail, PatientSummary, TimelineEvent } from '@/types/counter';
import { RELATIONS, type FamilyPayload, type PatientCard, type RepeatTest } from '@/types/household';

const ICON = { order: ListChecks, invoice: Receipt, payment: CircleDollarSign, report: FileText } as const;
const HREF: Record<TimelineEvent['type'], (id: string) => string | null> = {
    order: (id) => `/orders/${id}`, invoice: (id) => `/billing/invoices/${id}`, payment: () => null, report: () => null,
};

export default function PatientShow({ patient, timeline, family: initialFamily }: { patient: PatientDetail; timeline: TimelineEvent[]; family?: FamilyPayload }) {
    const { t } = useI18n();
    const money = useMoney();
    const [summary, setSummary] = useState<PatientSummary | null>(null);
    const [mergeOpen, setMergeOpen] = useState(false);
    const [tab, setTab] = useState<'overview' | 'family' | 'coverage'>(() => { const q = new URLSearchParams(window.location.search).get('tab'); return q === 'family' || q === 'coverage' ? q : 'overview'; });
    const [family, setFamily] = useState<FamilyPayload | undefined>(initialFamily);
    const [addFor, setAddFor] = useState<Pick<PatientCard, 'id' | 'name' | 'phone_hint'> | null>(null);
    const [recent, setRecent] = useState<RepeatTest[] | null>(null);
    const waOn = useFeature('whatsapp');
    const [noWa, setNoWa] = useState(patient.do_not_whatsapp ?? false);
    const [waBusy, setWaBusy] = useState(false);
    const toast = useToast();
    const ago = useAgo();
    const { can } = usePermission();

    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: PatientSummary }>(`/lab/patients/${patient.id}/summary`, undefined, ac.signal).then((r) => setSummary(r.data)).catch(() => undefined);
        return () => ac.abort();
    }, [patient.id]);

    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: RepeatTest[] }>(`/lab/patients/${patient.id}/recent-tests`, undefined, ac.signal).then((r) => setRecent(r.data)).catch(() => setRecent([]));
        return () => ac.abort();
    }, [patient.id]);

    const reloadFamily = () => api.get<{ data: FamilyPayload }>(`/lab/patients/${patient.id}/family`).then((r) => setFamily(r.data)).catch(() => undefined);
    const saveMembership = async (id: string, body: { household_relation?: string; is_guardian?: boolean }) => {
        try {
            await api.patch(`/lab/patients/${id}/household`, body);
            toast.success(t('hh.fam.relSaved'));
            await reloadFamily();
        } catch {
            toast.error(t('common.error'));
        }
    };
    const saveWhatsApp = async (value: boolean) => {
        setWaBusy(true);
        setNoWa(value);
        try {
            await api.put(`/patients/${patient.id}/whatsapp-preference`, { do_not_whatsapp: value });
            toast.success(t('ia.wa.saved'));
        } catch {
            setNoWa(!value);
            toast.error(t('common.error'));
        } finally {
            setWaBusy(false);
        }
    };
    const due = summary ? Number(summary.balance_due) : 0;
    const members = family?.members ?? [];

    return (
        <AppLayout
            title={patient.name}
            actions={
                <div className="no-print flex items-center gap-2">
                    <Can perm="orders.create">
                        <Link href={`/orders/create?patient=${patient.id}`} className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white shadow-sm hover:brightness-110">
                            <Plus className="size-4" aria-hidden />
                            <span className="max-sm:sr-only">{t('cn.order.new')}</span>
                        </Link>
                    </Can>
                </div>
            }
        >
            <PrintHeader title={`${t('cn.patient.sheet')}: ${patient.name}`} />
            <div className="no-print mb-4"><Tabs items={[{ key: 'overview', label: t('hh.fam.overview') }, { key: 'family', label: t('hh.fam.tab'), count: members.length > 1 ? members.length : undefined }, ...(can('insurance.view') ? [{ key: 'coverage' as const, label: t('ins.cov.tab') }] : [])]} value={tab} onChange={(k) => { setTab(k); const u = new URL(window.location.href); u.searchParams.set('tab', k); window.history.replaceState(window.history.state, '', u); }} /></div>
            {tab === 'coverage' ? <PatientCoverage patientId={patient.id} /> : tab === 'family' ? (
                <Card className="p-5 sm:p-6" data-testid="family-tab">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <h2 className="flex items-center gap-2 text-[15px] font-semibold text-ink"><UsersRound className="size-4" aria-hidden />{t('hh.fam.title2')} {family?.household?.phone_hint ? <span className="ltr-iso font-normal text-ink-3">{family.household.phone_hint}</span> : null}</h2>
                        {can('patients.create') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setAddFor({ id: patient.id, name: patient.name, phone_hint: family?.household?.phone_hint ?? null })} data-testid="add-family-member">{t('hh.find.addFamily')}</Button> : null}
                    </div>
                    {members.length <= 1 ? <p className="mb-4 rounded-xl bg-surface-2 px-4 py-3 text-[14px] text-ink-2">{t('hh.fam.empty')}</p> : null}
                    <ul className="grid gap-3 md:grid-cols-2" data-testid="family-members">
                        {members.map((m) => (
                            <li key={m.id} className={`rounded-xl bg-surface-2 p-3 ${m.id === patient.id ? 'ring-2 ring-accent' : 'ring-1 ring-line'}`}>
                                <div className="flex items-start gap-3"><PatientCardBody p={m} /></div>
                                <div className="mt-3 flex flex-wrap items-end gap-3">
                                    {can('patients.update') && family?.household ? (
                                        <>
                                            <div className="w-40"><Select label={t('hh.fam.relationShort')} value={m.relation ?? 'other'} onChange={(e) => void saveMembership(m.id, { household_relation: e.target.value })} options={RELATIONS.map((r) => ({ value: r, label: t(`hh.rel.${r}` as MessageKey) }))} /></div>
                                            <Checkbox label={t('hh.card.guardian')} checked={m.is_guardian} onChange={(e) => void saveMembership(m.id, { is_guardian: e.target.checked })} />
                                        </>
                                    ) : null}
                                    <div className="ms-auto flex gap-2">
                                        {m.id !== patient.id ? <Link href={`/patients/${m.id}`} className="inline-flex h-8 items-center rounded-[10px] bg-surface px-3 text-[13px] font-medium shadow-sm hover:bg-hover">{t('hh.fam.open')}</Link> : <Badge tone="accent">{t('hh.fam.you')}</Badge>}
                                        <Can perm="orders.create"><Link href={`/orders/create?patient=${m.id}`} className="inline-flex h-8 items-center rounded-[10px] bg-accent-solid px-3 text-[13px] font-medium text-white shadow-sm hover:brightness-110">{t('hh.fam.newOrder')}</Link></Can>
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : (
            <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                <div className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5 sm:p-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0">
                                <h2 className="text-xl font-semibold tracking-tight text-ink">{patient.name}</h2>
                                <p className="mt-0.5 text-[14px] text-ink-3">
                                    <span className="ltr-iso">{patient.mrn}</span> · {patient.sex ? t(`patient.${patient.sex}`) : ''} · {ageLabel(patient.dob)}
                                </p>
                                <div className="mt-2 flex flex-wrap gap-1.5"><FlagBadges vip={patient.is_vip} infectious={patient.is_infectious_risk} pregnant={patient.is_pregnant} />{patient.is_difficult_draw ? <Badge tone="warning">{t('cn.flag.difficult')}</Badge> : null}{waOn && noWa ? <Badge tone="neutral"><BellOff className="size-3.5" aria-hidden />{t('ia.wa.badge')}</Badge> : null}{waOn && patient.whatsapp_opted_out ? <Badge tone="warning">{t('ia.wa.optBadge')}</Badge> : null}</div>
                            </div>
                            <div className="no-print flex flex-wrap gap-2">
                                <Can perm="patients.update"><Link href={`/patients/${patient.id}/edit`} className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-4 text-sm font-medium shadow-sm hover:bg-hover"><Pencil className="size-4" aria-hidden />{t('cn.edit')}</Link></Can>
                                <Can perm="patients.merge"><Button icon={<GitMerge className="size-4" aria-hidden />} onClick={() => setMergeOpen(true)}>{t('cn.patient.merge')}</Button></Can>
                                <PrintButton title={patient.name} />
                            </div>
                        </div>
                        {patient.alert_note ? (
                            <p role="note" className="mt-4 flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                                {patient.alert_note}
                            </p>
                        ) : null}
                        <dl className="mt-5 grid grid-cols-2 gap-4 sm:grid-cols-3">
                            <KeyValue label={t('patient.phone')}><span className="ltr-iso">{patient.phone}</span></KeyValue>
                            <KeyValue label="CNIC"><span className="ltr-iso">{patient.cnic}</span></KeyValue>
                            <KeyValue label={t('cn.patient.email')}><span className="ltr-iso">{patient.email}</span></KeyValue>
                            <KeyValue label={t('patient.dob')}>{patient.dob ? `${formatDate(patient.dob)}${patient.dob_is_estimated ? ` (${t('cn.patient.estimated')})` : ''}` : ''}</KeyValue>
                            <KeyValue label={t('cn.patient.bloodGroup')}>{patient.blood_group}</KeyValue>
                            <KeyValue label={t('patient.city')}>{patient.city}</KeyValue>
                            <KeyValue label={t('cn.patient.guardian')}>{patient.guardian_name}</KeyValue>
                            <KeyValue className="col-span-2" label={t('cn.patient.address')}>{patient.address}</KeyValue>
                        </dl>
                    </Card>

                    <Card className="p-5 sm:p-6" data-testid="recent-tests">
                        <SectionTitle>{t('hh.rep.recent')}</SectionTitle>
                        {recent === null ? <p className="text-[14px] text-ink-3">{t('common.loading')}</p> : recent.length === 0 ? <p className="text-[14px] text-ink-3">{t('hh.rep.recentEmpty')}</p> : (
                            <ul className="flex flex-col">
                                {recent.slice(0, 12).map((r) => (
                                    <li key={r.test_id} className="flex items-center justify-between gap-3 border-b border-line py-2 text-[14px] last:border-0">
                                        <span className="min-w-0 truncate"><span className="ltr-iso text-ink-3">{r.code}</span> {r.name}</span>
                                        <span className="flex shrink-0 items-center gap-2">
                                            <span className="text-xs text-ink-3">{formatDate(r.last_done_at)} · {ago(r.days_ago)}</span>
                                            {r.status === 'within_window' ? <Badge tone="warning">{t('hh.rep.warning')}</Badge> : r.status === 'open_today' ? <Badge tone="danger">{t('hh.rep.openOrder')}</Badge> : null}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    <Card className="p-5 sm:p-6">
                        <SectionTitle>{t('cn.patient.timeline')}</SectionTitle>
                        {timeline.length === 0 ? (
                            <EmptyState icon={ListChecks} title={t('cn.patient.noHistory')} />
                        ) : (
                            <ol className="flex flex-col" data-testid="timeline">
                                {timeline.map((e) => {
                                    const Icon = ICON[e.type];
                                    const href = HREF[e.type](e.id);
                                    const row = (
                                        <>
                                            <span className="grid size-9 shrink-0 place-items-center rounded-full bg-active text-ink-2"><Icon className="size-4" aria-hidden /></span>
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-[14px] font-medium text-ink">{t(`cn.tl.${e.type}`)} <span className="ltr-iso">{e.title}</span></span>
                                                <span className="block text-xs text-ink-3">{formatDate(e.at, true)}</span>
                                            </span>
                                            {e.amount ? <span className="text-[14px] tabular-nums text-ink-2">{money(e.amount)}</span> : null}
                                            <Badge tone="neutral">{e.status}</Badge>
                                        </>
                                    );
                                    return (
                                        <li key={`${e.type}-${e.id}`} className="border-b border-line last:border-0">
                                            {href ? <Link href={href} className="flex items-center gap-3 rounded-lg px-1 py-3 hover:bg-hover">{row}</Link> : <div className="flex items-center gap-3 px-1 py-3">{row}</div>}
                                        </li>
                                    );
                                })}
                            </ol>
                        )}
                    </Card>
                </div>

                <aside className="flex min-w-0 flex-col gap-5">
                    <Can perm="results.view"><TrendsPanel base={`/patients/${patient.id}/result-history`} testId="staff-trends" /></Can>
                    <Can perm="patients.view"><VitalsCard patientId={patient.id} /></Can>
                    {waOn ? <Card className="p-5 sm:p-6" data-testid="whatsapp-card">
                        <SectionTitle>{t('ia.wa.title')}</SectionTitle>
                        <div className="flex items-start gap-3">
                            <MessageCircle className="mt-0.5 size-5 shrink-0 text-ink-3" aria-hidden />
                            <div className="min-w-0 flex-1">
                                <p className="text-[14px] font-medium text-ink">{t('ia.wa.switch')}</p>
                                <p className="mt-1 text-[13px] text-ink-3" data-testid="wa-state">{noWa ? t('ia.wa.on') : t('ia.wa.off')}</p>
                            </div>
                            <Switch checked={noWa} onChange={(v) => void saveWhatsApp(v)} label={t('ia.wa.switch')} disabled={waBusy || !can('patients.update')} data-testid="wa-switch" />
                        </div>
                        {patient.whatsapp_opted_out ? <p role="note" className="mt-4 rounded-xl bg-warning-soft px-4 py-3 text-[13px] text-warning" data-testid="wa-optout">{t('ia.wa.optedOut')}</p> : null}
                    </Card> : null}

                    <Card className="p-5 sm:p-6" data-testid="balance-card">
                        <SectionTitle>{t('cn.patient.balance')}</SectionTitle>
                        {summary ? (
                            <>
                                <p className={`text-3xl font-semibold tabular-nums ${due > 0 ? 'text-danger' : 'text-success'}`} data-testid="balance-due">{money(summary.balance_due)}</p>
                                <p className="text-[14px] text-ink-3">{due > 0 ? t('cn.patient.owes') : t('cn.patient.settled')}</p>
                                <dl className="mt-4 grid grid-cols-2 gap-3 text-[14px]">
                                    <KeyValue label={t('cn.patient.billed')}>{money(summary.billed)}</KeyValue>
                                    <KeyValue label={t('cn.patient.paid')}>{money(summary.paid)}</KeyValue>
                                    <KeyValue label={t('cn.patient.orders')}>{summary.order_count}</KeyValue>
                                    <KeyValue label={t('cn.patient.lastVisit')}>{summary.last_order_at ? formatDate(summary.last_order_at) : ''}</KeyValue>
                                </dl>
                                {summary.open_invoices.length > 0 ? (
                                    <ul className="mt-4 flex flex-col gap-1.5">
                                        {summary.open_invoices.map((i) => (
                                            <li key={i.id}>
                                                <Link href={`/billing/invoices/${i.id}`} className="flex items-center justify-between gap-2 rounded-lg bg-surface-2 px-3 py-2 text-[14px] hover:bg-hover">
                                                    <span className="ltr-iso">{i.invoice_no}</span>
                                                    <span className="tabular-nums text-danger">{money(i.balance)}</span>
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                ) : null}
                            </>
                        ) : (
                            <p className="text-[14px] text-ink-3">{t('common.loading')}</p>
                        )}
                    </Card>
                </aside>
            </div>
            )}
            <FamilyMemberSheet anchor={addFor} onClose={() => setAddFor(null)} onCreated={() => void reloadFamily()} />
            <MergeSheet open={mergeOpen} onClose={() => setMergeOpen(false)} patient={patient} />
        </AppLayout>
    );
}

/** Merge THIS patient (the duplicate) into another (the survivor): orders, invoices and payments move; this record is retired. */
function MergeSheet({ open, onClose, patient }: { open: boolean; onClose: () => void; patient: PatientDetail }) {
    const { t } = useI18n();
    const toast = useToast();
    const [survivor, setSurvivor] = useState<AsyncOption | null>(null);
    const form = useApiForm({ survivor_id: '' });
    const go = async () => {
        if (!survivor) return;
        try {
            const res = await form.submit<{ message: string; data: { id: string } }>('POST', `/lab/patients/${patient.id}/merge`, { survivor_id: survivor.value });
            toast.success(res.message);
            router.visit(`/patients/${res.data.id}`);
        } catch {
            /* shown below */
        }
    };
    return (
        <Sheet
            open={open}
            onClose={onClose}
            title={t('cn.merge.title')}
            description={t('cn.merge.desc', { name: patient.name })}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="danger" disabled={!survivor} loading={form.processing} onClick={() => void go()}>{t('cn.merge.confirm')}</Button>
                </>
            }
        >
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError} />
                <AsyncSelect label={t('cn.merge.survivor')} value={survivor} onChange={setSurvivor} loader={async (q, s) => (await patientLoader(q, s)).filter((o) => o.value !== patient.id)} hint={t('cn.merge.hint')} />
                {survivor ? <p className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('cn.merge.warn', { from: patient.name, to: survivor.label })}</p> : null}
            </div>
        </Sheet>
    );
}
