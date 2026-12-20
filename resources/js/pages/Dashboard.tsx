import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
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
import { ColumnChart, Donut, Gauge, Sparkline, StackBar, vizColor, type Slice } from '@/components/dashboard/viz';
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
        activity?: { orders?: Kpi; tests?: Kpi; patients?: Kpi; reports?: Kpi; critical?: Kpi; days: Array<{ date: string; orders: number; net: number; collected: number; criticals?: number }> };
        revenue?: { net: Kpi; collected: Kpi; discount: Kpi; refunded: Kpi };
        departments?: Array<{ id: string; name: string; ordered: number; approved: number; breaches: number; tat_minutes: number | null; revenue?: number }>;
        tat_minutes?: number | null;
        live?: Partial<Record<'to_verify' | 'to_approve' | 'critical_calls' | 'dues_total' | 'dues_overdue' | 'low_stock' | 'expiring' | 'qc_attention' | 'appointments_today' | 'no_shows_today' | 'home_pending' | 'transfers_incoming' | 'transfers_outgoing' | 'repeat_tests_today', number>>;
        referrers?: Array<{ id: string; name: string; orders: number; revenue: number }>;
        payment_mix?: Array<{ method: string; count: number; amount: number }>;
        top_tests?: Array<{ id: string; name: string; count: number; revenue?: number }>;
        funnel?: Record<'collected' | 'received' | 'resulted' | 'approved' | 'released', number>;
        tat_median?: { hours: number; lines: number; target_hours: number | null } | null;
        branch_compare?: Array<{ id: string; name: string; orders?: number; revenue?: number }>;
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

    const compactMoney = (v: number) => (v >= 1_000_000 ? `${(v / 1_000_000).toFixed(1)}M` : v >= 1000 ? `${Math.round(v / 100) / 10}k` : String(Math.round(v)));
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
            <Segmented<Preset> label={t('ad.dash.range')} value={preset} onChange={choose} options={PRESETS.map((p) => ({ value: p, label: presetLabel[p] }))} />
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
    const kpis: Array<{ key: string; label: string; icon: LucideIcon; kpi: Kpi; fmt: (v: number) => string; good: 'up' | 'down'; href?: string; spark?: ReactNode }> = [];
    if (s.revenue) kpis.push({ key: 'net', label: t('ad.dash.net'), icon: TrendingUp, kpi: s.revenue.net, fmt: money, good: 'up', href: navHref('billing') }, { key: 'collected', label: t('ad.dash.collected'), icon: Receipt, kpi: s.revenue.collected, fmt: money, good: 'up', href: navHref('billing') });
    if (s.activity?.orders) kpis.push({ key: 'orders', label: t('ad.dash.orders'), icon: ClipboardList, kpi: s.activity.orders, fmt: num, good: 'up', href: dated(ordersHref) });
    if (s.activity?.tests) kpis.push({ key: 'tests', label: t('ad.dash.tests'), icon: FlaskConical, kpi: s.activity.tests, fmt: num, good: 'up', href: dated(ordersHref) });
    if (s.activity?.patients) kpis.push({ key: 'patients', label: t('ad.dash.patients'), icon: Users, kpi: s.activity.patients, fmt: num, good: 'up', href: navHref('patients') });
    if (s.activity?.critical) kpis.push({ key: 'critical', label: t('ad.dash.criticals'), icon: Activity, kpi: s.activity.critical, fmt: num, good: 'down', href: approvalsHref, spark: days.some((d) => (d.criticals ?? 0) > 0) ? <Sparkline values={days.map((d) => d.criticals ?? 0)} color="var(--danger)" /> : undefined });

    const depts = s.departments ?? [];
    const peakDay = days.reduce<(typeof days)[number] | null>((best, d) => (best === null || d.orders > best.orders ? d : best), null);
    const byDept = (id: string) => (ordersHref ? `${ordersHref}?filter[department_id]=${id}&filter[from]=${stats.range.from}&filter[to]=${stats.range.to}` : undefined);
    const deptSlices: Slice[] = depts.filter((d) => d.ordered > 0).map((d, i) => ({ label: d.name, value: d.ordered, color: vizColor(i), href: byDept(d.id) }));
    const revSlices: Slice[] = depts.filter((d) => (d.revenue ?? 0) > 0).map((d, i) => ({ label: d.name, value: d.revenue ?? 0, color: vizColor(i), href: byDept(d.id) }));
    const mix = s.payment_mix ?? [];
    const mixSlices: Slice[] = mix.map((m, i) => ({ label: t(`nd.dash.pay.${m.method}` as never), value: m.amount, color: vizColor(i), href: dated(navHref('billing')) }));
    const topTests = s.top_tests ?? [];
    const fn = s.funnel;
    const funnelKeys = ['collected', 'received', 'resulted', 'approved', 'released'] as const;
    const funnelHref: Record<(typeof funnelKeys)[number], string | undefined> = { collected: navHref('samples') ? `/samples?filter[from]=${stats.range.from}&filter[to]=${stats.range.to}` : undefined, received: navHref('samples') ? `/samples?filter[from]=${stats.range.from}&filter[to]=${stats.range.to}` : undefined, resulted: resultsHref, approved: approvalsHref, released: navHref('reports') ? `/reports?filter[from]=${stats.range.from}&filter[to]=${stats.range.to}` : undefined };
    const funnelSlices: Slice[] = fn && funnelKeys.some((k) => fn[k] > 0) ? funnelKeys.map((k, i) => ({ label: t(`nd.dash.fn.${k}` as never), value: fn[k], color: vizColor(i), href: funnelHref[k] })) : [];
    const branchRows = s.branch_compare ?? [];
    const branchHasData = branchRows.some((b) => (b.orders ?? 0) > 0 || (b.revenue ?? 0) > 0);
    const tatMed = s.tat_median ?? null;
    const hoursText = (h: number) => t('nd.dash.hoursUnit', { n: h.toFixed(1) });
    const totalApproved = depts.reduce((a, d) => a + d.approved, 0);
    const totalBreaches = depts.reduce((a, d) => a + d.breaches, 0);
    const onTime = totalApproved > 0 ? Math.max(0, 100 - (totalBreaches / totalApproved) * 100) : null;
    const collectRate = s.revenue && s.revenue.net.value > 0 ? Math.min(100, (s.revenue.collected.value / s.revenue.net.value) * 100) : null;
    const stages: Slice[] = [];
    if (counts.samples !== null) stages.push({ label: t('nd.dash.stage.receive'), value: counts.samples, color: vizColor(0), href: '/samples?filter[waiting_receive]=1' });
    if (counts.results !== null) stages.push({ label: t('nd.dash.stage.enter'), value: counts.results, color: vizColor(1), href: '/worklist?filter[stage]=to_enter' });
    if (live?.to_verify !== undefined) stages.push({ label: t('nd.dash.stage.verify'), value: live.to_verify, color: vizColor(3), href: approvalsHref });
    if (live?.to_approve !== undefined) stages.push({ label: t('nd.dash.stage.approve'), value: live.to_approve, color: vizColor(2), href: approvalsHref });
    if (counts.release !== null) stages.push({ label: t('nd.dash.stage.release'), value: counts.release, color: vizColor(4), href: '/reports?filter[held]=1' });
    const hasAnything = queues.length > 0 || attention.length > 0 || kpis.length > 0 || depts.length > 0;
    const hasCharts = mixSlices.length > 0 || topTests.length > 0 || funnelSlices.length > 0 || branchHasData || tatMed !== null || (s.revenue && days.length > 0) || (s.activity?.orders && days.length > 0) || depts.length > 0 || (s.referrers?.length ?? 0) > 0 || stages.length > 0;

    return (
        <AppLayout title={t('nav.i.dashboard')} wide>
            <div aria-busy={busy} className="mx-auto flex max-w-[1400px] flex-col gap-8">
                <div className="flex min-w-0 flex-wrap items-end justify-between gap-4">
                    <div className="min-w-0">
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

                {kpis.length > 0 ? (
                    <section aria-labelledby="dash-kpis">
                        <SectionHeading id="dash-kpis" title={t('ui.dash.keyFigures')} hint={t('ui.dash.keyFiguresHint')} />
                        <ul className="grid grid-cols-2 gap-3 md:grid-cols-3 2xl:grid-cols-6" aria-label={t('ad.dash.kpis')}>
                            {kpis.map((k) => <li key={k.key}><StatCard label={k.label} icon={k.icon} value={k.fmt(k.kpi.value)} loading={busy} delta={{ value: k.kpi.delta_percent, good: k.good }} href={k.href} spark={k.spark} /></li>)}
                        </ul>
                    </section>
                ) : null}

                {hasCharts ? (
                    <section aria-labelledby="dash-trends">
                        <SectionHeading id="dash-trends" title={t('nd.dash.insights')} hint={t('nd.dash.insightsHint')} />
                        <div className={cn('grid grid-cols-1 gap-4 transition-opacity xl:grid-cols-2 [&>*]:min-w-0', busy && 'opacity-60')} data-testid="dash-charts">
                            {s.revenue && days.length > 0 ? (
                                <ChartFrame title={t('ad.dash.revTrend')} subtitle={t('ad.dash.revSub')} href={navHref('billing')}
                                    legend={<Legend items={[{ label: t('ad.dash.net'), color: 'var(--viz-1)' }, { label: t('ad.dash.collected'), color: 'var(--viz-2)' }]} />}
                                    table={<DataTable head={[t('ad.f.date'), t('ad.dash.net'), t('ad.dash.collected')]} rows={days.map((d) => [formatDate(d.date), money(d.net), money(d.collected)])} />}>
                                    <TrendChart name={t('ad.dash.net')} points={days.map((d) => ({ label: label(d.date), value: d.net, compare: d.collected }))} compareLabel={t('ad.dash.collected')} compareColor="var(--viz-2)" format={(v) => (v >= 1000 ? `${Math.round(v / 100) / 10}k` : String(Math.round(v)))} />
                                </ChartFrame>
                            ) : null}
                            {s.activity?.orders && days.length > 0 ? (
                                <ChartFrame title={t('nd.dash.ordersPerDay')} subtitle={peakDay ? t('nd.dash.ordersPerDaySub', { v: num(peakDay.orders), d: label(peakDay.date) }) : t('ad.dash.orderSub', { n: num(s.activity.orders.value) })} href={dated(ordersHref)}
                                    table={<DataTable head={[t('ad.f.date'), t('ad.dash.orders')]} rows={days.map((d) => [formatDate(d.date), d.orders])} />}>
                                    <ColumnChart name={t('ad.dash.orders')} points={days.map((d) => ({ label: label(d.date), value: d.orders }))} format={num} />
                                </ChartFrame>
                            ) : null}
                            {deptSlices.length > 0 ? (
                                <ChartFrame title={t('nd.dash.deptMix')} subtitle={t('nd.dash.deptMixSub')} href={dated(ordersHref)}
                                    table={<DataTable head={[t('ad.f.department'), t('ad.dash.ordered'), t('ad.dash.approved'), t('ad.dash.tat'), t('ad.dash.breaches')]} rows={depts.map((d) => [d.name, d.ordered, d.approved, minutes(d.tat_minutes, t), d.breaches])} />}>
                                    <Donut slices={deptSlices} totalLabel={t('ad.dash.tests')} format={num} />
                                </ChartFrame>
                            ) : null}
                            {revSlices.length > 0 ? (
                                <ChartFrame title={t('nd.dash.deptRevenue')} subtitle={t('ad.dash.net')} href={dated(ordersHref)}
                                    table={<DataTable head={[t('ad.f.department'), t('ad.dash.net')]} rows={depts.map((d) => [d.name, money(d.revenue ?? 0)])} />}>
                                    <Donut slices={revSlices} totalLabel={t('nd.dash.total')} total={compactMoney(revSlices.reduce((a, x) => a + x.value, 0))} format={money} compact={compactMoney} />
                                </ChartFrame>
                            ) : null}
                            {onTime !== null || collectRate !== null ? (
                                <ChartFrame title={t('nd.dash.onTime')} subtitle={t('nd.dash.onTimeSub')} href={approvalsHref}
                                    table={<DataTable head={[t('ad.f.department'), t('ad.dash.approved'), t('ad.dash.breaches'), t('ad.dash.tat')]} rows={depts.map((d) => [d.name, d.approved, d.breaches, minutes(d.tat_minutes, t)])} />}>
                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        {onTime !== null ? <div><Gauge value={onTime} label={t('nd.dash.onTime')} note={`${t('nd.dash.onTimeNote', { late: num(totalBreaches), n: num(totalApproved) })}${s.tat_minutes ? ` · ${t('nd.dash.avgTat', { v: minutes(s.tat_minutes, t) })}` : ''}`} /></div> : null}
                                        {collectRate !== null ? <div><p className="text-center text-[13px] font-medium text-ink-2">{t('nd.dash.collectRate')}</p><Gauge value={collectRate} label={t('nd.dash.collectRate')} note={t('nd.dash.collectRateSub')} good={85} watch={65} /></div> : null}
                                    </div>
                                </ChartFrame>
                            ) : null}
                            {stages.length > 0 ? (
                                <ChartFrame title={t('nd.dash.pending')} subtitle={t('nd.dash.pendingSub')}
                                    table={<DataTable head={[t('nd.dash.pending'), t('ad.dash.orders')]} rows={stages.map((x) => [x.label, x.value])} />}>
                                    <StackBar segments={stages} format={num} />
                                </ChartFrame>
                            ) : null}
                            {depts.some((d) => d.tat_minutes !== null) ? (
                                <ChartFrame title={t('ad.dash.tatTitle')} subtitle={s.tat_minutes ? t('ad.dash.tatAvg', { v: minutes(s.tat_minutes, t) }) : undefined} href={approvalsHref}
                                    table={<DataTable head={[t('ad.f.department'), t('ad.dash.tat'), t('ad.dash.breaches')]} rows={depts.filter((d) => d.tat_minutes !== null).map((d) => [d.name, minutes(d.tat_minutes, t), d.breaches])} />}>
                                    <BarList color="var(--viz-2)" rows={depts.filter((d) => d.tat_minutes !== null).map((d) => ({ label: d.name, value: d.tat_minutes ?? 0, note: d.breaches > 0 ? t('ad.dash.late', { n: d.breaches }) : undefined }))} format={(v) => minutes(v, t)} />
                                </ChartFrame>
                            ) : null}
                            {mixSlices.length > 0 ? (
                                <ChartFrame title={t('nd.dash.payMix')} subtitle={t('nd.dash.payMixSub')} href={dated(navHref('billing'))}
                                    table={<DataTable head={[t('nd.dash.payments'), t('nd.dash.count'), t('ad.dash.collected')]} rows={mix.map((m, i) => [mixSlices[i]?.label ?? m.method, m.count, money(m.amount)])} />}>
                                    <Donut slices={mixSlices} totalLabel={t('ad.dash.collected')} total={compactMoney(mixSlices.reduce((a, x) => a + x.value, 0))} format={money} compact={compactMoney} />
                                </ChartFrame>
                            ) : null}
                            {topTests.length > 0 ? (
                                <ChartFrame title={t('nd.dash.topTests')} subtitle={t('nd.dash.topTestsSub')} href={dated(ordersHref)}
                                    table={<DataTable head={[t('ad.f.name'), t('nd.dash.count'), ...(s.revenue ? [t('ad.dash.net')] : [])]} rows={topTests.map((x) => [x.name, x.count, ...(s.revenue ? [money(x.revenue ?? 0)] : [])])} />}>
                                    <BarList color="var(--viz-3)" rows={topTests.map((x) => ({ label: x.name, value: x.count, note: x.revenue !== undefined ? money(x.revenue) : undefined }))} format={num} />
                                </ChartFrame>
                            ) : null}
                            {funnelSlices.length > 0 ? (
                                <ChartFrame title={t('nd.dash.funnel')} subtitle={t('nd.dash.funnelSub')} href={funnelHref.collected}
                                    table={<DataTable head={[t('nd.dash.fn.stage'), t('nd.dash.count')]} rows={funnelSlices.map((x) => [x.label, x.value])} />}>
                                    <BarList color="var(--viz-1)" rows={funnelSlices.map((x) => ({ label: x.label, value: x.value }))} format={num} />
                                </ChartFrame>
                            ) : null}
                            {tatMed ? (
                                <ChartFrame title={t('nd.dash.tatMedian')} subtitle={t('nd.dash.tatMedianSub', { n: num(tatMed.lines) })} href={approvalsHref}
                                    table={<DataTable head={[t('nd.dash.tatMedian'), ...(tatMed.target_hours !== null ? [t('nd.dash.tatTarget', { v: '' })] : [])]} rows={[[hoursText(tatMed.hours), ...(tatMed.target_hours !== null ? [hoursText(tatMed.target_hours)] : [])]]} />}>
                                    <p className="text-[34px] leading-10 font-semibold tabular-nums text-ink" role="img" aria-label={`${t('nd.dash.tatMedian')}: ${hoursText(tatMed.hours)}`}>{hoursText(tatMed.hours)}</p>
                                    {tatMed.target_hours !== null ? <p className="mt-1 text-[13px] text-ink-3">{t('nd.dash.tatTarget', { v: hoursText(tatMed.target_hours) })}</p> : null}
                                </ChartFrame>
                            ) : null}
                            {branchHasData ? (
                                <ChartFrame title={t('nd.dash.branches')} subtitle={t('nd.dash.branchesSub')} href={dated(ordersHref)}
                                    table={<DataTable head={[t('nd.dash.branch'), ...(branchRows.some((b) => b.orders !== undefined) ? [t('ad.dash.orders')] : []), ...(branchRows.some((b) => b.revenue !== undefined) ? [t('ad.dash.net')] : [])]} rows={branchRows.map((b) => [b.name, ...(b.orders !== undefined ? [b.orders] : []), ...(b.revenue !== undefined ? [money(b.revenue)] : [])])} />}>
                                    <div className="grid gap-5">
                                        {branchRows.some((b) => b.orders !== undefined) ? <div><p className="mb-2 text-[13px] font-medium text-ink-2">{t('ad.dash.orders')}</p><BarList color="var(--viz-3)" rows={branchRows.map((b) => ({ label: b.name, value: b.orders ?? 0 }))} format={num} /></div> : null}
                                        {branchRows.some((b) => b.revenue !== undefined) ? <div><p className="mb-2 text-[13px] font-medium text-ink-2">{t('ad.dash.net')}</p><BarList color="var(--viz-1)" rows={branchRows.map((b) => ({ label: b.name, value: b.revenue ?? 0 }))} format={money} /></div> : null}
                                    </div>
                                </ChartFrame>
                            ) : null}
                            {s.referrers && s.referrers.length > 0 ? (
                                <ChartFrame title={t('ad.dash.referrers')} subtitle={t('ad.dash.refSub')} href={dated(navHref('referrers') ?? ordersHref)}
                                    table={<DataTable head={[t('ad.f.name'), t('ad.dash.orders'), t('ad.dash.net')]} rows={s.referrers.map((r) => [r.name, r.orders, money(r.revenue)])} />}>
                                    <BarList rows={s.referrers.map((r) => ({ label: r.name, value: r.revenue, note: t('ad.dash.nOrders', { n: r.orders }) }))} format={money} />
                                </ChartFrame>
                            ) : null}
                        </div>
                    </section>
                ) : null}

                {queues.length > 0 ? (
                    <section aria-labelledby="dash-queues" data-testid="dash-queues">
                        <SectionHeading id="dash-queues" title={t('ui.dash.queues')} hint={t('ui.dash.queuesHint')} />
                        <ul className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                            {queues.map((q) => <li key={q.key}><QueueCard testId={`queue-${q.key}`} label={q.label} hint={q.hint} icon={q.icon} href={q.href} count={q.count} capped={q.capped} hot={q.hot} /></li>)}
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
            </div>
        </AppLayout>
    );
}
