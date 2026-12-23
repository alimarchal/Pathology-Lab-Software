import { useState } from 'react';
import { ChartFrame, DataTable, Legend } from '@/components/admin/charts';
import { BarChart } from '@/components/dashboard/BarChart';
import { compactAmount, dayLong, dayShort, formatCount, isolate, monthLong, monthShort, useCompactMoney } from '@/components/dashboard/format';
import type { DashboardStats, Point } from '@/components/dashboard/types';
import { Tabs } from '@/components/ui';
import { useMoney } from '@/lib/counter';
import { useI18n } from '@/lib/i18n';

type Span = 'days' | 'months';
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
    return (d: number | null) => (d === null ? '' : ` · ${t('dash.delta', { d: isolate(`\u200e${d > 0 ? '+' : ''}${d}%`) })}`);
}

/** Billed against collected. Only rendered for people with `analytics.financial` (the server sends no amounts otherwise). */
export function MoneyChart({ activity, revenue }: { activity: Activity; revenue: NonNullable<DashboardStats['sections']['revenue']> }) {
    const { t } = useI18n();
    const money = useMoney();
    const compactMoney = useCompactMoney();
    const delta = useDelta();
    const s = useSpan(activity);
    const billed = t('dash.billed');
    const collected = t('dash.collected');
    return (
        <ChartFrame
            title={t('dash.money')}
            subtitle={s.months ? undefined : `${t('dash.moneySub', { billed: isolate(compactMoney(revenue.net.value)), collected: isolate(compactMoney(revenue.collected.value)) })}${delta(revenue.collected.delta_percent)}`}
            legend={s.picker}
            table={<DataTable head={[t('dash.date'), billed, collected]} rows={s.points.map((p, i) => [s.titles[i] ?? '', money(p.net), money(p.collected)])} />}
        >
            <BarChart
                label={t('dash.money')}
                labels={s.labels}
                titles={s.titles}
                axis={compactAmount}
                format={money}
                series={[
                    { key: 'net', label: billed, color: 'var(--viz-1)', values: s.points.map((p) => Number(p.net ?? 0)) },
                    { key: 'collected', label: collected, color: 'var(--viz-2)', values: s.points.map((p) => Number(p.collected ?? 0)) },
                ]}
            />
            <div className="mt-2"><Legend items={[{ label: billed, color: 'var(--viz-1)' }, { label: collected, color: 'var(--viz-2)' }]} /></div>
        </ChartFrame>
    );
}

export function OrdersChart({ activity, total }: { activity: Activity; total: NonNullable<Activity['orders']> }) {
    const { t } = useI18n();
    const delta = useDelta();
    const s = useSpan(activity);
    return (
        <ChartFrame
            title={t('dash.orders')}
            subtitle={s.months ? undefined : `${t('dash.ordersSub', { n: formatCount(total.value) })}${delta(total.delta_percent)}`}
            legend={s.picker}
            table={<DataTable head={[t('dash.date'), t('dash.orders')]} rows={s.points.map((p, i) => [s.titles[i] ?? '', formatCount(p.orders ?? 0)])} />}
        >
            <BarChart label={t('dash.orders')} labels={s.labels} titles={s.titles} axis={formatCount} format={formatCount} series={[{ key: 'orders', label: t('dash.orders'), color: 'var(--viz-1)', values: s.points.map((p) => p.orders ?? 0) }]} />
        </ChartFrame>
    );
}
