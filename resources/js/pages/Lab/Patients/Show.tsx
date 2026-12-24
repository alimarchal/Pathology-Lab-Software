import { useEffect, useState, type ReactNode } from 'react';
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, BellOff, CircleDollarSign, FileText, GitMerge, ListChecks, Pencil, Plus, Receipt, KeyRound } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Checkbox, EmptyState, LinkButton, Select, Sheet, Switch, Tabs, useToast } from '@/components/ui';
import { PortalLoginSheet } from '@/components/counter/PortalLoginSheet';
import { RowActions } from '@/components/datalist/RowActions';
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
import { ageLabel, statusLabel, useMoney } from '@/lib/counter';
import { cn } from '@/lib/cn';
import type { PatientDetail, PatientSummary, TimelineEvent } from '@/types/counter';
import { RELATIONS, type FamilyPayload, type PatientCard, type RepeatTest } from '@/types/household';

const ICON = { order: ListChecks, invoice: Receipt, payment: CircleDollarSign, report: FileText } as const;
const HREF: Record<TimelineEvent['type'], (id: string) => string | null> = {
    order: (id) => `/orders/${id}`, invoice: (id) => `/billing/invoices/${id}`, payment: () => null, report: () => null,
};

/** History rows shown before "Show all". */
const HISTORY_FIRST = 8;
type Tab = 'overview' | 'results' | 'family' | 'coverage';
const TABS: ReadonlyArray<string> = ['overview', 'results', 'family', 'coverage'];

export default function PatientShow({ patient, timeline, family: initialFamily }: { patient: PatientDetail; timeline: TimelineEvent[]; family?: FamilyPayload }) {
    const { t } = useI18n();
    const money = useMoney();
    const [summary, setSummary] = useState<PatientSummary | null>(null);
    const [mergeOpen, setMergeOpen] = useState(false);
    const [portalOpen, setPortalOpen] = useState(false);
    const [tab, setTab] = useState<Tab>(() => { const q = new URLSearchParams(window.location.search).get('tab'); return q && TABS.includes(q) ? (q as Tab) : 'overview'; });
    const [family, setFamily] = useState<FamilyPayload | undefined>(initialFamily);
    const [addFor, setAddFor] = useState<Pick<PatientCard, 'id' | 'name' | 'phone_hint'> | null>(null);
    const [recent, setRecent] = useState<RepeatTest[] | null>(null);
    const waOn = useFeature('whatsapp');
    const [noWa, setNoWa] = useState(patient.do_not_whatsapp ?? false);
    const [waBusy, setWaBusy] = useState(false);
    const toast = useToast();
    const ago = useAgo();
    const [allHistory, setAllHistory] = useState(false);
    const { can } = usePermission();
    const pick = (k: Tab) => {
        setTab(k);
        const u = new URL(window.location.href);
        u.searchParams.set('tab', k);
        window.history.replaceState(window.history.state, '', u);
    };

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

    const tabs: Array<{ key: Tab; label: string; count?: number }> = [
        { key: 'overview', label: t('hh.fam.overview') },
        { key: 'results', label: t('hh.fam.results') },
        { key: 'family', label: t('hh.fam.tab'), count: members.length > 1 ? members.length : undefined },
        ...(can('insurance.view') ? [{ key: 'coverage' as const, label: t('ins.cov.tab') }] : []),
    ];
    const details: Array<{ label: string; value: ReactNode }> = [
        { label: t('patient.phone'), value: patient.phone ? <span className="ltr-iso">{patient.phone}</span> : null },
        { label: 'CNIC', value: patient.cnic ? <span className="ltr-iso">{patient.cnic}</span> : null },
        { label: t('patient.dob'), value: patient.dob ? `${formatDate(patient.dob)}${patient.dob_is_estimated ? ` (${t('cn.patient.estimated')})` : ''}` : null },
        { label: t('cn.patient.guardian'), value: patient.guardian_name },
        { label: t('cn.patient.bloodGroup'), value: patient.blood_group ? <span className="ltr-iso">{patient.blood_group}</span> : null },
        { label: t('cn.patient.email'), value: patient.email ? <span className="ltr-iso">{patient.email}</span> : null },
        { label: t('cn.patient.address'), value: [patient.address, patient.city].filter(Boolean).join(', ') },
    ];

    return (
        <AppLayout
            title={patient.name}
            subtitle={
                <span className="flex flex-wrap items-center gap-1.5">
                    <span className="me-1"><span className="ltr-iso">{patient.mrn}</span>{patient.sex ? ` · ${t(`patient.${patient.sex}`)}` : ''} · {ageLabel(patient.dob)}</span>
                    <FlagBadges vip={patient.is_vip} infectious={patient.is_infectious_risk} pregnant={patient.is_pregnant} />
                    {patient.is_difficult_draw ? <Badge tone="warning">{t('cn.flag.difficult')}</Badge> : null}
                    {waOn && noWa ? <Badge tone="neutral"><BellOff className="size-3.5" aria-hidden />{t('ia.wa.badge')}</Badge> : null}
                    {waOn && patient.whatsapp_opted_out ? <Badge tone="warning">{t('ia.wa.optBadge')}</Badge> : null}
                </span>
            }
            actions={
                <div className="no-print flex items-center gap-2">
                    <PrintButton title={patient.name} iconOnly />
                    <RowActions actions={[{ key: 'portal', label: t('pl.title'), icon: <KeyRound className="size-4 text-ink-3" aria-hidden />, onClick: () => setPortalOpen(true), hidden: !can('portal.manage_accounts') }, { key: 'merge', label: t('cn.patient.merge'), icon: <GitMerge className="size-4 text-ink-3" aria-hidden />, onClick: () => setMergeOpen(true), hidden: !can('patients.merge') }]} />
                    <Can perm="patients.update"><LinkButton href={`/patients/${patient.id}/edit`} icon={<Pencil className="size-4" aria-hidden />}>{t('cn.edit')}</LinkButton></Can>
                    <Can perm="orders.create"><LinkButton href={`/orders/create?patient=${patient.id}`} variant="primary" icon={<Plus className="size-4" aria-hidden />}>{t('cn.order.new')}</LinkButton></Can>
                </div>
            }
        >
            {portalOpen ? <PortalLoginSheet patientId={patient.id} name={patient.name} onClose={() => setPortalOpen(false)} /> : null}
            <PrintHeader title={`${t('cn.patient.sheet')}: ${patient.name}`} />
            {patient.alert_note ? (
                <p role="note" className="mb-4 flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">
                    <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                    {patient.alert_note}
                </p>
            ) : null}
            <div className="no-print mb-4 whitespace-nowrap"><Tabs items={tabs} value={tab} onChange={pick} /></div>

            {tab === 'coverage' ? <PatientCoverage patientId={patient.id} /> : null}

            {tab === 'results' ? (
                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                    <Can perm="results.view"><TrendsPanel base={`/patients/${patient.id}/result-history`} testId="staff-trends" /></Can>
                    <Can perm="patients.view"><VitalsCard patientId={patient.id} /></Can>
                </div>
            ) : null}

            {tab === 'family' ? (
                <Card className="p-5" data-testid="family-tab">
                    <SectionTitle action={can('patients.create') ? <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setAddFor({ id: patient.id, name: patient.name, phone_hint: family?.household?.phone_hint ?? null })} data-testid="add-family-member">{t('hh.find.addFamily')}</Button> : null}>
                        {t('hh.fam.title2')} {family?.household?.phone_hint ? <span className="ltr-iso font-normal text-ink-3">{family.household.phone_hint}</span> : null}
                    </SectionTitle>
                    <ul className="divide-y divide-line" data-testid="family-members">
                        {members.map((m) => (
                            <li key={m.id} className="flex flex-wrap items-center gap-x-6 gap-y-3 py-3">
                                <div className="flex min-w-[16rem] flex-1 items-start gap-3"><PatientCardBody p={m} /></div>
                                {can('patients.update') && family?.household ? (
                                    <div className="flex items-end gap-4">
                                        <div className="w-36"><Select label={t('hh.fam.relationShort')} value={m.relation ?? 'other'} onChange={(e) => void saveMembership(m.id, { household_relation: e.target.value })} options={RELATIONS.map((r) => ({ value: r, label: t(`hh.rel.${r}` as MessageKey) }))} /></div>
                                        <Checkbox className="pb-2" label={t('hh.card.guardian')} checked={m.is_guardian} onChange={(e) => void saveMembership(m.id, { is_guardian: e.target.checked })} />
                                    </div>
                                ) : null}
                                <div className="flex min-w-24 items-center justify-end gap-2">
                                    {m.id === patient.id ? <Badge tone="accent">{t('hh.fam.you')}</Badge> : (
                                        <>
                                            <LinkButton size="sm" href={`/patients/${m.id}`}>{t('hh.fam.open')}</LinkButton>
                                            <Can perm="orders.create"><LinkButton size="sm" href={`/orders/create?patient=${m.id}`}>{t('hh.fam.newOrder')}</LinkButton></Can>
                                        </>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                    {members.length <= 1 ? <p className="mt-2 text-[14px] text-ink-3">{t('hh.fam.empty')}</p> : null}
                </Card>
            ) : null}

            {tab === 'overview' ? (
                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                    <Card className="min-w-0 divide-y divide-line">
                        <section className="p-5">
                            <SectionTitle>{t('cn.patient.timeline')}</SectionTitle>
                            {timeline.length === 0 ? <EmptyState icon={ListChecks} title={t('cn.patient.noHistory')} /> : (
                                <>
                                    <ol className="flex flex-col divide-y divide-line" data-testid="timeline">
                                        {timeline.slice(0, allHistory ? undefined : HISTORY_FIRST).map((e) => {
                                            const Icon = ICON[e.type];
                                            const href = e.type === 'invoice' && !can('invoices.view') ? null : HREF[e.type](e.id);
                                            const row = (
                                                <>
                                                    <Icon className="size-4 shrink-0 text-ink-3" aria-hidden />
                                                    <span className="min-w-0 flex-1">
                                                        <span className="block text-[14px] text-ink">{t(`cn.tl.${e.type}`)} <span className="ltr-iso">{e.title}</span></span>
                                                        <span className="block text-xs text-ink-3">{formatDate(e.at, true)}</span>
                                                    </span>
                                                    {e.amount ? <span className="text-[14px] tabular-nums text-ink-2">{money(e.amount)}</span> : null}
                                                    <Badge tone="neutral">{statusLabel(e.status)}</Badge>
                                                </>
                                            );
                                            return (
                                                <li key={`${e.type}-${e.id}`}>
                                                    {href ? <Link href={href} className="-mx-2 flex items-center gap-3 rounded-lg px-2 py-2 hover:bg-hover">{row}</Link> : <div className="flex items-center gap-3 py-2">{row}</div>}
                                                </li>
                                            );
                                        })}
                                    </ol>
                                    {!allHistory && timeline.length > HISTORY_FIRST ? <Button size="sm" variant="ghost" className="no-print -ms-3 mt-2" onClick={() => setAllHistory(true)}>{t('cn.patient.showAll', { n: timeline.length })}</Button> : null}
                                </>
                            )}
                        </section>
                        <section className="p-5" data-testid="recent-tests">
                            <SectionTitle>{t('hh.rep.recent')}</SectionTitle>
                            {recent === null ? <p className="text-[14px] text-ink-3">{t('common.loading')}</p> : recent.length === 0 ? <p className="text-[14px] text-ink-3">{t('hh.rep.recentEmpty')}</p> : (
                                <ul className="flex flex-col divide-y divide-line">
                                    {recent.slice(0, 12).map((r) => (
                                        <li key={r.test_id} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 py-2 text-[14px]">
                                            <span className="min-w-0 truncate"><span className="ltr-iso text-ink-3">{r.code}</span> {r.name}</span>
                                            <span className="flex shrink-0 items-center gap-2">
                                                <span className="text-xs text-ink-3">{formatDate(r.last_done_at)} · {ago(r.days_ago)}</span>
                                                {r.status === 'within_window' ? <Badge tone="warning">{t('hh.rep.warning')}</Badge> : r.status === 'open_today' ? <Badge tone="danger">{t('hh.rep.openOrder')}</Badge> : null}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </section>
                    </Card>

                    <Card className="min-w-0 divide-y divide-line">
                        <section className="p-5" data-testid="balance-card">
                            <SectionTitle>{t('cn.patient.balance')}</SectionTitle>
                            {summary ? (
                                <>
                                    <p className={cn('text-2xl font-semibold tabular-nums', due > 0 ? 'text-danger' : 'text-ink')} data-testid="balance-due">{money(summary.balance_due)}</p>
                                    {summary.open_invoices.length > 0 ? (
                                        <ul className="mt-2 divide-y divide-line">
                                            {summary.open_invoices.map((i) => (
                                                <li key={i.id}>
                                                    {can('invoices.view') ? <Link href={`/billing/invoices/${i.id}`} className="-mx-2 flex items-center justify-between gap-2 rounded-lg px-2 py-2 text-[14px] hover:bg-hover">
                                                        <span className="ltr-iso">{i.invoice_no}</span>
                                                        <span className="tabular-nums text-danger">{money(i.balance)}</span>
                                                    </Link> : <div className="-mx-2 flex items-center justify-between gap-2 rounded-lg px-2 py-2 text-[14px]">
                                                        <span className="ltr-iso">{i.invoice_no}</span>
                                                        <span className="tabular-nums text-danger">{money(i.balance)}</span>
                                                    </div>}
                                                </li>
                                            ))}
                                        </ul>
                                    ) : null}
                                    <dl className="mt-3 grid grid-cols-2 gap-3">
                                        <KeyValue label={t('cn.patient.billed')}>{money(summary.billed)}</KeyValue>
                                        <KeyValue label={t('cn.patient.paid')}>{money(summary.paid)}</KeyValue>
                                        <KeyValue label={t('cn.patient.orders')}>{summary.order_count}</KeyValue>
                                        <KeyValue label={t('cn.patient.lastVisit')}>{summary.last_order_at ? formatDate(summary.last_order_at) : ''}</KeyValue>
                                    </dl>
                                </>
                            ) : <p className="text-[14px] text-ink-3">{t('common.loading')}</p>}
                        </section>
                        <section className="p-5">
                            <SectionTitle>{t('cn.order.details')}</SectionTitle>
                            <dl className="flex flex-col gap-3">{details.map((d) => <KeyValue key={d.label} label={d.label}>{d.value}</KeyValue>)}</dl>
                        </section>
                        {waOn ? (
                            <section className="no-print p-5" data-testid="whatsapp-card">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="text-[14px] font-medium text-ink">{t('ia.wa.switch')}</p>
                                        <p className="mt-0.5 text-[13px] text-ink-3" data-testid="wa-state">{noWa ? t('ia.wa.on') : t('ia.wa.off')}</p>
                                    </div>
                                    <Switch checked={noWa} onChange={(v) => void saveWhatsApp(v)} label={t('ia.wa.switch')} disabled={waBusy || !can('patients.update')} data-testid="wa-switch" />
                                </div>
                                {patient.whatsapp_opted_out ? <p role="note" className="mt-3 text-[13px] text-warning" data-testid="wa-optout">{t('ia.wa.optedOut')}</p> : null}
                            </section>
                        ) : null}
                    </Card>
                </div>
            ) : null}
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
