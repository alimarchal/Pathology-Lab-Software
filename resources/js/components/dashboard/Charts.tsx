import { useState, type ReactNode } from 'react';
import { ChartFrame, DataTable, Legend } from '@/components/admin/charts';
import { BarChart } from '@/components/dashboard/BarChart';
import { compactAmount, dayLong, dayShort, formatCount, isolate, monthLong, monthShort, useCompactMoney } from '@/components/dashboard/format';
import type { DashboardStats, Point } from '@/components/dashboard/types';
import { Tabs } from '@/components/ui';
import { useMoney } from '@/lib/counter';
import { useI18n } from '@/lib/i18n';

type Span = 'days' | 'months';
type Revenue = NonNullable<DashboardStats['sections']['revenue']>;
type Activity = NonNullable<DashboardStats['sections']['activity']>;

/** "30 days | 12 months" for one chart, and the points and labels that go with it. */
function useSpan(activity: Activity) {
    const { t } = useI18n();
    const [span, setSpan] = useState<Span>('days');
    const months = span === 'months';
    const points: Point[] = activity[span];
    return {
        months,
        points,
        labels: points.map((p) => (months ? monthShort(p.date) : dayShort(p.date))),
        titles: points.map((p) => (months ? monthLong(p.date) : dayLong(p.date))),
        picker: <Tabs<Span> items={[{ key: 'days', label: t('dash.span.days') }, { key: 'months', label: t('dash.span.months') }]} value={span} onChange={setSpan} />,
    };
}

function useDelta() {
    const { t } = useI18n();
    return (d: number | null) => (d === null ? null : t('dash.delta', { d: isolate(`\u200e${d > 0 ? '+' : ''}${Math.round(d)}%`) }));
}

const HEIGHT = 240;
const total = (points: Point[], key: 'net' | 'collected') => points.reduce((sum, p) => sum + Number(p[key] ?? 0), 0);

/** The one chart of the page: money for people who may see it, orders for everyone else. */
export function TrendChart({ activity, revenue }: { activity: Activity; revenue?: Revenue }) {
    if (revenue) return <MoneyChart activity={activity} revenue={revenue} />;
    return activity.orders ? <OrdersChart activity={activity} total={activity.orders} /> : null;
}

/** Under the chart: the legend, and how this period compares with the one before. */
function Foot({ note, children }: { note: string | null; children?: ReactNode }) {
    if (!note && !children) return null;
    return <div className="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-[13px] text-ink-3">{children}{note ? <span className="ms-auto">{note}</span> : null}</div>;
}

function NoData() {
    const { t } = useI18n();
    return <p className="grid place-items-center text-[14px] text-ink-3" style={{ height: HEIGHT }}>{t('nd.dash.noData')}</p>;
}

/** Billed against collected. Only rendered for people with `analytics.financial` (the server sends no amounts otherwise). */
function MoneyChart({ activity, revenue }: { activity: Activity; revenue: Revenue }) {
    const { t } = useI18n();
    const money = useMoney();
    const compactMoney = useCompactMoney();
    const delta = useDelta();
    const s = useSpan(activity);
    const billed = t('dash.billed');
    const collected = t('dash.collected');
    const sums = s.months ? { net: total(s.points, 'net'), collected: total(s.points, 'collected') } : { net: revenue.net.value, collected: revenue.collected.value };
    const empty = Number(sums.net) === 0 && Number(sums.collected) === 0;
    return (
        <ChartFrame
            title={t('dash.money')}
            subtitle={empty ? undefined : `${t('dash.moneySub', { billed: isolate(compactMoney(sums.net)), collected: isolate(compactMoney(sums.collected)) })}`}
            legend={s.picker}
            table={<DataTable head={[t('dash.date'), billed, collected]} rows={s.points.map((p, i) => [s.titles[i] ?? '', money(p.net), money(p.collected)])} />}
        >
            {empty ? <NoData /> : <BarChart
                height={HEIGHT}
                label={t('dash.money')}
                labels={s.labels}
                titles={s.titles}
                axis={compactAmount}
                format={money}
                series={[
                    { key: 'net', label: billed, color: 'var(--viz-1)', values: s.points.map((p) => Number(p.net ?? 0)) },
                    { key: 'collected', label: collected, color: 'var(--viz-3)', values: s.points.map((p) => Number(p.collected ?? 0)) },
                ]}
            />}
            <Foot note={s.months || empty ? null : delta(revenue.collected.delta_percent)}><Legend items={[{ label: billed, color: 'var(--viz-1)' }, { label: collected, color: 'var(--viz-3)' }]} /></Foot>
        </ChartFrame>
    );
}

export function OrdersChart({ activity, total }: { activity: Activity; total: NonNullable<Activity['orders']> }) {
    const { t } = useI18n();
    const delta = useDelta();
    const s = useSpan(activity);
    const count = s.months ? s.points.reduce((sum, p) => sum + (p.orders ?? 0), 0) : total.value;
    return (
        <ChartFrame
            title={t('dash.orders')}
            subtitle={count === 0 ? undefined : t('dash.ordersSub', { n: formatCount(count) })}
            legend={s.picker}
            table={<DataTable head={[t('dash.date'), t('dash.orders')]} rows={s.points.map((p, i) => [s.titles[i] ?? '', formatCount(p.orders ?? 0)])} />}
        >
            {count === 0 ? <NoData /> : <BarChart height={HEIGHT} label={t('dash.orders')} labels={s.labels} titles={s.titles} axis={formatCount} format={formatCount} series={[{ key: 'orders', label: t('dash.orders'), color: 'var(--viz-1)', values: s.points.map((p) => p.orders ?? 0) }]} />}
            <Foot note={s.months || count === 0 ? null : delta(total.delta_percent)} />
        </ChartFrame>
    );
}
