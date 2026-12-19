import { useCallback, useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { ArrowLeftRight, Banknote, Boxes, CalendarCheck, CalendarClock, CalendarX2, ClipboardCheck, ClipboardList, FileCheck2, FlaskConical, Home, Microscope, PhoneCall, Plus, Receipt, Repeat2, RotateCw, ShieldAlert, TestTubes, TrendingUp, UserPlus, Users, Activity, type LucideIcon } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { MissingPricesHint } from '@/components/admin/MissingPricesHint';
import { RangeCoverageHint } from '@/components/admin/RangeCoverageHint';
import { ClinicalSignoffHint, type SignoffHint } from '@/components/admin/ClinicalSignoffHint';
import { Button, Select, Input, EmptyState, Segmented } from '@/components/ui';
import { AttentionTile, QueueCard, QuickAction, SectionHeading, StatCard } from '@/components/dashboard/cards';
import { usePermission } from '@/lib/permissions';
import type { SharedProps } from '@/types/shared';
import { BarList, ChartFrame, DataTable, Legend, TrendChart } from '@/components/admin/charts';
import { A } from '@/lib/admin/api';
import { api } from '@/lib/http';
import { useMoney } from '@/lib/counter';
import { formatDate, isoDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

interface Kpi { value: number; previous: number; delta_percent: number | null }
interface Stats {
    range: { from: string; to: string; days: number };
    branch_id: string | null;
    sections: {
        activity?: { orders?: Kpi; tests?: Kpi; patients?: Kpi; reports?: Kpi; critical?: Kpi; days: Array<{ date: string; orders: number; net: number; collected: number }> };
        revenue?: { net: Kpi; collected: Kpi; discount: Kpi; refunded: Kpi };
        departments?: Array<{ id: string; name: string; ordered: number; approved: number; breaches: number; tat_minutes: number | null; revenue?: number }>;
        tat_minutes?: number | null;
        live?: Partial<Record<'to_verify' | 'to_approve' | 'critical_calls' | 'dues_total' | 'dues_overdue' | 'low_stock' | 'expiring' | 'qc_attention' | 'appointments_today' | 'no_shows_today' | 'home_pending' | 'transfers_incoming' | 'transfers_outgoing' | 'repeat_tests_today', number>>;
        referrers?: Array<{ id: string; name: string; orders: number; revenue: number }>;
    };
    can: { operations: boolean; money: boolean };
}
interface Props { clinical_signoff?: SignoffHint | null; stats: Stats; branches: Array<{ id: string; name: string }>; missing_prices?: number | null; range_coverage?: { parameters: number; with_range: number; needed: number; percent: number } | null }

const PRESETS = ['today', '7', '30', '90', 'month', 'custom'] as const;
type Preset = (typeof PRESETS)[number];

function rangeFor(p: Preset): { from: string; to: string } | null {
    const today = new Date();
    const to = isoDate(today);
    if (p === 'today') return { from: to, to };
    if (p === 'month') return { from: isoDate(new Date(today.getFullYear(), today.getMonth(), 1)), to };
    if (p === 'custom') return null;
    const f = new Date(today);
    f.setDate(f.getDate() - (Number(p) - 1));
    return { from: isoDate(f), to };
}

const minutes = (m: number | null | undefined, t: ReturnType<typeof useI18n>['t']) => (m === null || m === undefined ? '-' : m >= 120 ? t('ad.dash.hours', { n: (m / 60).toFixed(1) }) : t('ad.dash.mins', { n: m }));

interface QueueCounts { samples: number | null; results: number | null; resultsCapped: boolean; release: number | null }
const NO_COUNTS: QueueCounts = { samples: null, results: null, resultsCapped: false, release: null };

export default function Dashboard({ stats: initial, branches, missing_prices, range_coverage, clinical_signoff }: Props) {
    const { t } = useI18n();
    const moneyFull = useMoney();
    const money = useCallback((v: number) => moneyFull(Math.round(v)).replace(/[.,]00$/, ''), [moneyFull]);
    const page = usePage<SharedProps>();
    const user = page.props.auth?.user;
    const navItems = page.props.nav?.items ?? [];
    const { can, canAny } = usePermission();
    /** A link is offered only when the server put its screen in this person's menu (permission and feature switches already applied). */
    const navHref = useCallback((key: string): string | undefined => navItems.find((i) => i.key === key)?.href, [navItems]);
    const [stats, setStats] = useState<Stats>(initial);
    const [preset, setPreset] = useState<Preset>('30');
    const [from, setFrom] = useState(initial.range.from);
    const [to, setTo] = useState(initial.range.to);
    const [branch, setBranch] = useState('');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [counts, setCounts] = useState<QueueCounts>(NO_COUNTS);
    const [tick, setTick] = useState(0);
    const first = useRef(true);

    const load = useCallback((f: string, e: string, b: string) => {
        setBusy(true);
        api.get<Stats>(`${A}/dashboard`, { from: f, to: e, ...(b ? { branch_id: b } : {}) }).then((r) => { setStats(r); setErr(null); }).catch(() => setErr(t('ui.dash.error'))).finally(() => setBusy(false));
    }, [t]);
    useEffect(() => {
        if (first.current) { first.current = false; return; }
        load(from, to, branch);
    }, [from, to, branch, tick, load]);

    // Live work-queue counts come from the lists the queues themselves open (one tiny request each, only for screens this person may use).
    const wantSamples = can('samples.view') && navHref('samples') !== undefined;
    const wantResults = can('results.view') && navHref('results') !== undefined;
    const wantRelease = can('reports.view') && navHref('reports') !== undefined;
    useEffect(() => {
        let alive = true;
        const part = (patch: Partial<QueueCounts>) => { if (alive) setCounts((c) => ({ ...c, ...patch })); };
        if (wantSamples) api.get<{ samples: { total: number } }>('/lab/samples', { 'filter[waiting_receive]': 1, per_page: 1 }).then((r) => part({ samples: r.samples.total })).catch(() => part({ samples: 0 }));
        if (wantResults) api.get<{ items: { total: number }; items_total_capped?: boolean }>('/lab/worklist', { 'filter[stage]': 'to_enter', per_page: 1 }).then((r) => part({ results: r.items.total, resultsCapped: r.items_total_capped === true })).catch(() => part({ results: 0 }));
        if (wantRelease) api.get<{ meta: { total: number } }>('/reports/list', { 'filter[held]': 1, per_page: 1 }).then((r) => part({ release: r.meta.total })).catch(() => part({ release: 0 }));
        return () => { alive = false; };
    }, [wantSamples, wantResults, wantRelease, tick]);

    const choose = (p: Preset) => {
        setPreset(p);
        const r = rangeFor(p);
        if (r) { setFrom(r.from); setTo(r.to); }
    };

    const s = stats.sections;
    const days = s.activity?.days ?? [];
    const label = (iso: string) => formatDate(iso).replace(/,? \d{4}$/, '');
    const num = (v: number) => new Intl.NumberFormat().format(Math.round(v));
    const live = s.live;
    const presetLabel: Record<Preset, string> = { today: t('ui.dash.today'), '7': t('ui.dash.d7'), '30': t('ui.dash.d30'), '90': t('ad.dash.r.90'), month: t('ad.dash.r.month'), custom: t('ad.dash.r.custom') };

    const filters = (
        <div className="no-print flex w-full min-w-0 flex-wrap items-end gap-3 sm:w-auto">
            <Segmented<Preset> className="max-w-[calc(100vw-5rem)]" label={t('ad.dash.range')} value={preset} onChange={choose} options={PRESETS.map((p) => ({ value: p, label: presetLabel[p] }))} />
            {preset === 'custom' ? (
                <>
                    <div className="w-40"><Input label={t('ad.f.from')} type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></div>
                    <div className="w-40"><Input label={t('ad.f.to')} type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></div>
                </>
            ) : null}
            {branches.length > 1 ? <div className="w-48"><Select label={t('ad.f.branch')} value={branch} onChange={(e) => setBranch(e.target.value)} options={[{ value: '', label: t('ad.dash.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} /></div> : null}
            <Button variant="ghost" icon={<RotateCw className={cn('size-4', busy && 'animate-spin')} aria-hidden />} onClick={() => setTick((n) => n + 1)} aria-label={t('ui.dash.refresh')} title={t('ui.dash.refresh')} />
        </div>
    );

    // ---- quick actions: only what this person may do AND what the menu shows (a switched-off feature never appears)
    const quick: Array<{ key: string; label: string; icon: LucideIcon; href: string; primary?: boolean }> = [];
    const newOrder = navHref('new_order');
    if (newOrder) quick.push({ key: 'order', label: t('ui.dash.qa.order'), icon: Plus, href: newOrder, primary: true });
    if (can('patients.create') && navHref('patients')) quick.push({ key: 'patient', label: t('ui.dash.qa.patient'), icon: UserPlus, href: '/patients/create' });
    if (can('samples.collect') && navHref('samples')) quick.push({ key: 'collect', label: t('ui.dash.qa.collect'), icon: TestTubes, href: '/samples/collect' });
    const resultsHref = navHref('results');
    if (can('results.enter') && resultsHref) quick.push({ key: 'results', label: t('ui.dash.qa.results'), icon: Microscope, href: resultsHref });
    const approvalsHref = navHref('approvals');
    if (canAny(['results.approve', 'imaging.approve']) && approvalsHref) quick.push({ key: 'approve', label: t('ui.dash.qa.approve'), icon: ClipboardCheck, href: approvalsHref });

    // ---- work queues
    const queues: Array<{ key: string; label: string; hint: string; icon: LucideIcon; href: string; count: number | null; capped?: boolean; hot?: boolean }> = [];
    if (wantSamples) queues.push({ key: 'samples', label: t('ui.dash.q.samples'), hint: t('ui.dash.q.samplesHint'), icon: TestTubes, href: '/samples?filter[waiting_receive]=1', count: counts.samples });
    if (wantResults) queues.push({ key: 'results', label: t('ui.dash.q.results'), hint: t('ui.dash.q.resultsHint'), icon: ClipboardList, href: '/worklist?filter[stage]=to_enter', count: counts.results, capped: counts.resultsCapped });
    if (live?.to_approve !== undefined && approvalsHref) queues.push({ key: 'approval', label: t('ui.dash.q.approval'), hint: t('ui.dash.q.approvalHint'), icon: ClipboardCheck, href: approvalsHref, count: live.to_approve, hot: true });
    if (wantRelease) queues.push({ key: 'release', label: t('ui.dash.q.release'), hint: t('ui.dash.q.releaseHint'), icon: FileCheck2, href: '/reports?filter[held]=1', count: counts.release });

    // ---- attention tiles (to_approve now lives in the queues above)
    const attention: Array<{ key: string; icon: LucideIcon; label: string; value: string; href?: string; hot?: boolean; note?: string }> = [];
    if (live) {
        if (live.to_verify !== undefined) attention.push({ key: 'verify', icon: ClipboardCheck, label: t('ad.dash.toVerify'), value: num(live.to_verify), href: approvalsHref });
        if (live.critical_calls !== undefined) attention.push({ key: 'crit', icon: PhoneCall, label: t('ad.dash.criticalCalls'), value: num(live.critical_calls), href: approvalsHref, hot: live.critical_calls > 0 });
        if (live.dues_total !== undefined) attention.push({ key: 'dues', icon: Banknote, label: t('ad.dash.dues'), value: money(live.dues_total), href: navHref('billing') });
        if (live.low_stock !== undefined) attention.push({ key: 'low', icon: Boxes, label: t('ad.dash.lowStock'), value: num(live.low_stock), href: navHref('inventory'), hot: live.low_stock > 0 });
        if (live.expiring !== undefined) attention.push({ key: 'exp', icon: CalendarClock, label: t('ad.dash.expiring'), value: num(live.expiring), href: navHref('inventory') ? '/inventory/batches' : undefined });
        if (live.qc_attention !== undefined) attention.push({ key: 'qc', icon: ShieldAlert, label: t('ad.dash.qcAttention'), value: num(live.qc_attention), href: navHref('qc'), hot: live.qc_attention > 0 });
        if (live.appointments_today !== undefined) attention.push({ key: 'appt', icon: CalendarCheck, label: t('ia.dash.apptToday'), value: num(live.appointments_today), href: navHref('appointments') });
        if (live.no_shows_today !== undefined) attention.push({ key: 'noshow', icon: CalendarX2, label: t('ia.dash.noShows'), value: num(live.no_shows_today), href: navHref('appointments'), hot: live.no_shows_today > 0 });
        if (live.home_pending !== undefined) attention.push({ key: 'home', icon: Home, label: t('ia.dash.homePending'), value: num(live.home_pending), href: navHref('appointments') ? '/appointments/route-sheet' : undefined });
        if (live.transfers_incoming !== undefined) attention.push({ key: 'xin', icon: ArrowLeftRight, label: t('ia.dash.xferIn'), value: num(live.transfers_incoming), href: navHref('samples') ? '/samples/transfers' : undefined, hot: live.transfers_incoming > 0 });
        if (live.transfers_outgoing !== undefined) attention.push({ key: 'xout', icon: ArrowLeftRight, label: t('ia.dash.xferOut'), value: num(live.transfers_outgoing), href: navHref('samples') ? '/samples/transfers' : undefined });
        if (live.repeat_tests_today !== undefined) attention.push({ key: 'repeat', icon: Repeat2, label: t('ia.dash.repeat'), value: num(live.repeat_tests_today), href: navHref('orders'), note: t('ia.dash.repeatHint') });
    }

    // ---- key figures: each opens the list behind the number, for the same dates
    const ordersHref = navHref('orders');
    const dated = (base: string | undefined) => (base ? `${base}?filter[from]=${stats.range.from}&filter[to]=${stats.range.to}` : undefined);
    const kpis: Array<{ key: string; label: string; icon: LucideIcon; kpi: Kpi; fmt: (v: number) => string; good: 'up' | 'down'; href?: string }> = [];
    if (s.revenue) kpis.push({ key: 'net', label: t('ad.dash.net'), icon: TrendingUp, kpi: s.revenue.net, fmt: money, good: 'up', href: navHref('billing') }, { key: 'collected', label: t('ad.dash.collected'), icon: Receipt, kpi: s.revenue.collected, fmt: money, good: 'up', href: navHref('billing') });
    if (s.activity?.orders) kpis.push({ key: 'orders', label: t('ad.dash.orders'), icon: ClipboardList, kpi: s.activity.orders, fmt: num, good: 'up', href: dated(ordersHref) });
    if (s.activity?.tests) kpis.push({ key: 'tests', label: t('ad.dash.tests'), icon: FlaskConical, kpi: s.activity.tests, fmt: num, good: 'up', href: dated(ordersHref) });
    if (s.activity?.patients) kpis.push({ key: 'patients', label: t('ad.dash.patients'), icon: Users, kpi: s.activity.patients, fmt: num, good: 'up', href: navHref('patients') });
    if (s.activity?.critical) kpis.push({ key: 'critical', label: t('ad.dash.criticals'), icon: Activity, kpi: s.activity.critical, fmt: num, good: 'down', href: approvalsHref });

    const depts = s.departments ?? [];
    const hasAnything = queues.length > 0 || attention.length > 0 || kpis.length > 0 || depts.length > 0;
    const hasCharts = (s.revenue && days.length > 0) || (s.activity?.orders && days.length > 0) || depts.length > 0 || (s.referrers?.length ?? 0) > 0;

    return (
        <AppLayout title={t('nav.i.dashboard')} wide>
            <div aria-busy={busy} className="mx-auto flex max-w-[1400px] flex-col gap-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h2 className="text-[24px] leading-8 font-semibold tracking-tight text-ink">{t('ad.dash.hello', { name: user?.name?.split(' ')[0] ?? '' })}</h2>
                        <p className="mt-0.5 text-[14px] text-ink-3">{t('ui.dash.periodRange', { from: formatDate(stats.range.from), to: formatDate(stats.range.to) })}</p>
                    </div>
                    {filters}
                </div>
                <span className="sr-only" role="status">{busy ? t('ui.dash.updating') : ''}</span>
                {err ? <div className="flex items-center justify-between gap-3 rounded-xl border border-line bg-danger-soft px-4 py-3 text-[14px] text-danger" role="alert">{err}<Button size="sm" onClick={() => setTick((n) => n + 1)}>{t('ui.dash.retry')}</Button></div> : null}
                <MissingPricesHint count={missing_prices} />
                <ClinicalSignoffHint hint={clinical_signoff} />
                <RangeCoverageHint coverage={range_coverage} />
                {!hasAnything ? <EmptyState icon={FlaskConical} title={t('ad.dash.emptyTitle')} description={t('ad.dash.emptyHint')} /> : null}

                {quick.length > 0 ? (
                    <section aria-label={t('ui.dash.quick')} data-testid="dash-quick">
                        <ul className="flex flex-wrap gap-2">
                            {quick.map((q) => <li key={q.key}><QuickAction label={q.label} icon={q.icon} href={q.href} primary={q.primary} /></li>)}
                        </ul>
                    </section>
                ) : null}

                {queues.length > 0 ? (
                    <section aria-labelledby="dash-queues" data-testid="dash-queues">
                        <SectionHeading id="dash-queues" title={t('ui.dash.queues')} hint={t('ui.dash.queuesHint')} />
                        <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                            {queues.map((q) => <li key={q.key}><QueueCard testId={`queue-${q.key}`} label={q.label} hint={q.hint} icon={q.icon} href={q.href} count={q.count} capped={q.capped} hot={q.hot} /></li>)}
                        </ul>
                    </section>
                ) : null}

                {kpis.length > 0 ? (
                    <section aria-labelledby="dash-kpis">
                        <SectionHeading id="dash-kpis" title={t('ui.dash.keyFigures')} hint={t('ui.dash.keyFiguresHint')} />
                        <ul className="grid grid-cols-2 gap-4 md:grid-cols-3 2xl:grid-cols-6" aria-label={t('ad.dash.kpis')}>
                            {kpis.map((k) => <li key={k.key}><StatCard label={k.label} icon={k.icon} value={k.fmt(k.kpi.value)} loading={busy} delta={{ value: k.kpi.delta_percent, good: k.good }} href={k.href} /></li>)}
                        </ul>
                    </section>
                ) : null}

                {attention.length > 0 ? (
                    <section aria-labelledby="dash-attn">
                        <SectionHeading id="dash-attn" title={t('ad.dash.attention')} hint={t('ui.dash.attentionHint')} />
                        <ul className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6">
                            {attention.map((a) => <li key={a.key}><AttentionTile label={a.label} value={a.value} icon={a.icon} href={a.href} hot={a.hot} note={a.note} /></li>)}
                        </ul>
                    </section>
                ) : null}

                {hasCharts ? (
                    <section aria-labelledby="dash-trends">
                        <SectionHeading id="dash-trends" title={t('ui.dash.trends')} />
                        <div className={cn('grid grid-cols-1 gap-4 transition-opacity xl:grid-cols-2', busy && 'opacity-60')}>
                            {s.revenue && days.length > 0 ? (
                                <ChartFrame title={t('ad.dash.revTrend')} subtitle={t('ad.dash.revSub')}
                                    legend={<Legend items={[{ label: t('ad.dash.net'), color: 'var(--viz-1)' }, { label: t('ad.dash.collected'), color: 'var(--viz-2)' }]} />}
                                    table={<DataTable head={[t('ad.f.date'), t('ad.dash.net'), t('ad.dash.collected')]} rows={days.map((d) => [formatDate(d.date), money(d.net), money(d.collected)])} />}>
                                    <TrendChart name={t('ad.dash.net')} points={days.map((d) => ({ label: label(d.date), value: d.net, compare: d.collected }))} compareLabel={t('ad.dash.collected')} compareColor="var(--viz-2)" format={(v) => (v >= 1000 ? `${Math.round(v / 100) / 10}k` : String(Math.round(v)))} />
                                </ChartFrame>
                            ) : null}
                            {s.activity?.orders && days.length > 0 ? (
                                <ChartFrame title={t('ad.dash.orderTrend')} subtitle={t('ad.dash.orderSub', { n: num(s.activity.orders.value) })}
                                    table={<DataTable head={[t('ad.f.date'), t('ad.dash.orders')]} rows={days.map((d) => [formatDate(d.date), d.orders])} />}>
                                    <TrendChart name={t('ad.dash.orders')} color="var(--viz-3)" points={days.map((d) => ({ label: label(d.date), value: d.orders }))} format={(v) => String(Math.round(v))} />
                                </ChartFrame>
                            ) : null}
                            {depts.length > 0 ? (
                                <ChartFrame title={t('ad.dash.deptLoad')} subtitle={t('ad.dash.deptSub')}
                                    table={<DataTable head={[t('ad.f.department'), t('ad.dash.ordered'), t('ad.dash.approved'), t('ad.dash.tat'), t('ad.dash.breaches')]} rows={depts.map((d) => [d.name, d.ordered, d.approved, minutes(d.tat_minutes, t), d.breaches])} />}>
                                    <BarList rows={depts.map((d) => ({ label: d.name, value: d.ordered }))} format={num} />
                                </ChartFrame>
                            ) : null}
                            {depts.some((d) => d.tat_minutes !== null) ? (
                                <ChartFrame title={t('ad.dash.tatTitle')} subtitle={s.tat_minutes ? t('ad.dash.tatAvg', { v: minutes(s.tat_minutes, t) }) : undefined}
                                    table={<DataTable head={[t('ad.f.department'), t('ad.dash.tat'), t('ad.dash.breaches')]} rows={depts.filter((d) => d.tat_minutes !== null).map((d) => [d.name, minutes(d.tat_minutes, t), d.breaches])} />}>
                                    <BarList color="var(--viz-2)" rows={depts.filter((d) => d.tat_minutes !== null).map((d) => ({ label: d.name, value: d.tat_minutes ?? 0, note: d.breaches > 0 ? t('ad.dash.late', { n: d.breaches }) : undefined }))} format={(v) => minutes(v, t)} />
                                </ChartFrame>
                            ) : null}
                            {s.referrers && s.referrers.length > 0 ? (
                                <ChartFrame title={t('ad.dash.referrers')} subtitle={t('ad.dash.refSub')} className="xl:col-span-2"
                                    table={<DataTable head={[t('ad.f.name'), t('ad.dash.orders'), t('ad.dash.net')]} rows={s.referrers.map((r) => [r.name, r.orders, money(r.revenue)])} />}>
                                    <BarList rows={s.referrers.map((r) => ({ label: r.name, value: r.revenue, note: t('ad.dash.nOrders', { n: r.orders }) }))} format={money} />
                                </ChartFrame>
                            ) : null}
                        </div>
                    </section>
                ) : null}
            </div>
        </AppLayout>
    );
}
