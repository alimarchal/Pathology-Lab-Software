import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { AlertOctagon, ArrowDownRight, ArrowLeftRight, ArrowUpRight, Banknote, Boxes, CalendarCheck, CalendarClock, CalendarX2, ClipboardCheck, FlaskConical, Home, Minus, PhoneCall, Repeat2, ShieldAlert } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert } from '@/components/form';
import { MissingPricesHint } from '@/components/admin/MissingPricesHint';
import { RangeCoverageHint } from '@/components/admin/RangeCoverageHint';
import { ClinicalSignoffHint, type SignoffHint } from '@/components/admin/ClinicalSignoffHint';
import { Select, Input, Skeleton, EmptyState } from '@/components/ui';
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

const PRESETS = ['7', '30', '90', 'month', 'custom'] as const;
type Preset = (typeof PRESETS)[number];

function rangeFor(p: Preset): { from: string; to: string } | null {
    const today = new Date();
    const to = isoDate(today);
    if (p === 'month') return { from: isoDate(new Date(today.getFullYear(), today.getMonth(), 1)), to };
    if (p === 'custom') return null;
    const f = new Date(today);
    f.setDate(f.getDate() - (Number(p) - 1));
    return { from: isoDate(f), to };
}

const minutes = (m: number | null | undefined, t: ReturnType<typeof useI18n>['t']) => (m === null || m === undefined ? '-' : m >= 120 ? t('ad.dash.hours', { n: (m / 60).toFixed(1) }) : t('ad.dash.mins', { n: m }));

export default function Dashboard({ stats: initial, branches, missing_prices, range_coverage, clinical_signoff }: Props) {
    const { t } = useI18n();
    const moneyFull = useMoney();
    const money = useCallback((v: number) => moneyFull(Math.round(v)).replace(/[.,]00$/, ''), [moneyFull]);
    const user = usePage<{ auth?: { user?: { name?: string } } }>().props.auth?.user;
    const [stats, setStats] = useState<Stats>(initial);
    const [preset, setPreset] = useState<Preset>('30');
    const [from, setFrom] = useState(initial.range.from);
    const [to, setTo] = useState(initial.range.to);
    const [branch, setBranch] = useState('');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const first = useRef(true);

    const load = useCallback((f: string, e: string, b: string) => {
        setBusy(true);
        api.get<Stats>(`${A}/dashboard`, { from: f, to: e, ...(b ? { branch_id: b } : {}) }).then((r) => { setStats(r); setErr(null); }).catch(() => setErr(t('common.error'))).finally(() => setBusy(false));
    }, [t]);
    useEffect(() => {
        if (first.current) { first.current = false; return; }
        load(from, to, branch);
    }, [from, to, branch, load]);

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

    const filters = (
        <div className="no-print flex flex-wrap items-end gap-3">
            <div className="w-40"><Select label={t('ad.dash.range')} value={preset} onChange={(e) => choose(e.target.value as Preset)} options={PRESETS.map((p) => ({ value: p, label: t(`ad.dash.r.${p}` as 'ad.dash.r.7') }))} /></div>
            {preset === 'custom' ? (
                <>
                    <div className="w-40"><Input label={t('ad.f.from')} type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} /></div>
                    <div className="w-40"><Input label={t('ad.f.to')} type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} /></div>
                </>
            ) : null}
            {branches.length > 1 ? <div className="w-48"><Select label={t('ad.f.branch')} value={branch} onChange={(e) => setBranch(e.target.value)} options={[{ value: '', label: t('ad.dash.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} /></div> : null}
        </div>
    );

    const attention: Array<{ key: string; icon: typeof ClipboardCheck; label: string; value: string; href: string; hot?: boolean; note?: string }> = [];
    if (live) {
        if (live.to_verify !== undefined) attention.push({ key: 'verify', icon: ClipboardCheck, label: t('ad.dash.toVerify'), value: num(live.to_verify), href: '/approvals/queue' });
        if (live.to_approve !== undefined) attention.push({ key: 'approve', icon: ClipboardCheck, label: t('ad.dash.toApprove'), value: num(live.to_approve), href: '/approvals/queue' });
        if (live.critical_calls !== undefined) attention.push({ key: 'crit', icon: PhoneCall, label: t('ad.dash.criticalCalls'), value: num(live.critical_calls), href: '/approvals/queue', hot: live.critical_calls > 0 });
        if (live.dues_total !== undefined) attention.push({ key: 'dues', icon: Banknote, label: t('ad.dash.dues'), value: money(live.dues_total), href: '/billing' });
        if (live.low_stock !== undefined) attention.push({ key: 'low', icon: Boxes, label: t('ad.dash.lowStock'), value: num(live.low_stock), href: '/inventory', hot: live.low_stock > 0 });
        if (live.expiring !== undefined) attention.push({ key: 'exp', icon: CalendarClock, label: t('ad.dash.expiring'), value: num(live.expiring), href: '/inventory/batches' });
        if (live.qc_attention !== undefined) attention.push({ key: 'qc', icon: ShieldAlert, label: t('ad.dash.qcAttention'), value: num(live.qc_attention), href: '/qc', hot: live.qc_attention > 0 });
    }

    // front desk today: bookings, no-shows, tubes on the road, repeat tests (each card opens the screen that fixes it)
    const today: typeof attention = [];
    if (live) {
        if (live.appointments_today !== undefined) today.push({ key: 'appt', icon: CalendarCheck, label: t('ia.dash.apptToday'), value: num(live.appointments_today), href: '/appointments' });
        if (live.no_shows_today !== undefined) today.push({ key: 'noshow', icon: CalendarX2, label: t('ia.dash.noShows'), value: num(live.no_shows_today), href: '/appointments', hot: live.no_shows_today > 0 });
        if (live.home_pending !== undefined) today.push({ key: 'home', icon: Home, label: t('ia.dash.homePending'), value: num(live.home_pending), href: '/appointments/route-sheet' });
        if (live.transfers_incoming !== undefined) today.push({ key: 'xin', icon: ArrowLeftRight, label: t('ia.dash.xferIn'), value: num(live.transfers_incoming), href: '/samples/transfers', hot: live.transfers_incoming > 0 });
        if (live.transfers_outgoing !== undefined) today.push({ key: 'xout', icon: ArrowLeftRight, label: t('ia.dash.xferOut'), value: num(live.transfers_outgoing), href: '/samples/transfers' });
        if (live.repeat_tests_today !== undefined) today.push({ key: 'repeat', icon: Repeat2, label: t('ia.dash.repeat'), value: num(live.repeat_tests_today), href: '/orders', note: t('ia.dash.repeatHint') });
    }

    const kpis: Array<{ key: string; label: string; kpi: Kpi; fmt: (v: number) => string; good: 'up' | 'down' }> = [];
    if (s.revenue) kpis.push({ key: 'net', label: t('ad.dash.net'), kpi: s.revenue.net, fmt: money, good: 'up' }, { key: 'collected', label: t('ad.dash.collected'), kpi: s.revenue.collected, fmt: money, good: 'up' });
    if (s.activity?.orders) kpis.push({ key: 'orders', label: t('ad.dash.orders'), kpi: s.activity.orders, fmt: num, good: 'up' });
    if (s.activity?.tests) kpis.push({ key: 'tests', label: t('ad.dash.tests'), kpi: s.activity.tests, fmt: num, good: 'up' });
    if (s.activity?.patients) kpis.push({ key: 'patients', label: t('ad.dash.patients'), kpi: s.activity.patients, fmt: num, good: 'up' });
    if (s.activity?.critical) kpis.push({ key: 'critical', label: t('ad.dash.criticals'), kpi: s.activity.critical, fmt: num, good: 'down' });

    const depts = s.departments ?? [];
    const hasAnything = attention.length > 0 || today.length > 0 || kpis.length > 0 || depts.length > 0;

    return (
        <AppLayout title={t('nav.i.dashboard')} wide>
            <div aria-busy={busy} className={cn('flex flex-col gap-5 transition-opacity', busy && 'opacity-70')}>
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <p className="text-[15px] text-ink-2">{t('ad.dash.hello', { name: user?.name?.split(' ')[0] ?? '' })} <span className="text-ink-3">{formatDate(stats.range.from)} - {formatDate(stats.range.to)}</span></p>
                    {filters}
                </div>
                <FormAlert message={err} />
                <MissingPricesHint count={missing_prices} />
                <ClinicalSignoffHint hint={clinical_signoff} />
                <RangeCoverageHint coverage={range_coverage} />
                {!hasAnything ? <EmptyState icon={FlaskConical} title={t('ad.dash.emptyTitle')} description={t('ad.dash.emptyHint')} /> : null}

                {attention.length > 0 ? <Tiles id="dash-attn" title={t('ad.dash.attention')} tiles={attention} /> : null}
                {today.length > 0 ? <Tiles id="dash-today" title={t('ia.dash.front')} tiles={today} /> : null}

                {kpis.length > 0 ? (
                    <ul className="grid grid-cols-2 gap-3 md:grid-cols-3 2xl:grid-cols-6" aria-label={t('ad.dash.kpis')}>
                        {kpis.map(({ key, ...k }) => <KpiCard key={key} {...k} />)}
                    </ul>
                ) : null}

                <div className="grid grid-cols-1 gap-5 xl:grid-cols-2">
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
                {busy && !hasAnything ? <Skeleton className="h-40 w-full" /> : null}
            </div>
        </AppLayout>
    );
}

function Tiles({ id, title, tiles }: { id: string; title: string; tiles: Array<{ key: string; icon: typeof ClipboardCheck; label: string; value: string; href: string; hot?: boolean; note?: string }> }) {
    return (
        <section aria-labelledby={id}>
            <h2 id={id} className="mb-2 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{title}</h2>
            <ul className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-7">
                {tiles.map((a) => (
                    <li key={a.key}>
                        <Link href={a.href} className={cn('flex h-full flex-col gap-1 rounded-2xl p-3.5 shadow-sm transition hover:shadow-md', a.hot ? 'bg-warning-soft' : 'bg-surface')} title={a.note}>
                            <span className="flex items-center gap-1.5 text-[13px] text-ink-2">{a.hot ? <AlertOctagon className="size-4 text-warning" aria-hidden /> : <a.icon className="size-4 text-ink-3" aria-hidden />}{a.label}</span>
                            <span className="text-[22px] leading-7 font-semibold tabular-nums text-ink">{a.value}</span>
                            {a.note ? <span className="text-[12px] text-ink-3">{a.note}</span> : null}
                        </Link>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function KpiCard({ label, kpi, fmt, good }: { label: string; kpi: Kpi; fmt: (v: number) => string; good: 'up' | 'down' }) {
    const { t } = useI18n();
    const d = kpi.delta_percent;
    const dir = d === null || d === 0 ? 0 : d > 0 ? 1 : -1;
    const positive = dir === 0 ? null : (dir > 0) === (good === 'up');
    const Icon = dir > 0 ? ArrowUpRight : dir < 0 ? ArrowDownRight : Minus;
    return (
        <li className="rounded-2xl bg-surface p-4 shadow-sm">
            <p className="flex items-center gap-1.5 text-[13px] text-ink-2"><FlaskConical className="size-3.5 text-ink-3" aria-hidden />{label}</p>
            <p className="mt-1 text-[24px] leading-8 font-semibold tabular-nums text-ink">{fmt(kpi.value)}</p>
            <p className={cn('mt-0.5 inline-flex items-center gap-1 text-[13px] tabular-nums', positive === null ? 'text-ink-3' : positive ? 'text-success' : 'text-danger')}>
                <Icon className="size-4" aria-hidden />
                {d === null ? t('ad.dash.noPrev') : `${d > 0 ? '+' : ''}${d}%`}
                <span className="text-ink-3">{d === null ? '' : t('ad.dash.vsPrev')}</span>
            </p>
        </li>
    );
}
