import { useState } from 'react';
import { ChevronDown } from 'lucide-react';
import { BarList, ChartFrame, DataTable } from '@/components/admin/charts';
import { OrdersChart } from '@/components/dashboard/Charts';
import { Donut } from '@/components/dashboard/Donut';
import { formatCount, useCompactMoney } from '@/components/dashboard/format';
import type { DashboardStats, Insights as InsightData } from '@/components/dashboard/types';
import { Button, Skeleton } from '@/components/ui';
import { api } from '@/lib/http';
import { useMoney } from '@/lib/counter';
import { useI18n, type MessageKey } from '@/lib/i18n';

const STAGES = ['collected', 'received', 'resulted', 'approved', 'released'] as const;

/** The charts beyond the everyday one. Closed by default and loaded only when opened, so the dashboard stays short and quick. */
export function Insights({ stats }: { stats: DashboardStats }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [data, setData] = useState<InsightData | null>(null);
    const [failed, setFailed] = useState(false);
    const { activity, revenue } = stats.sections;

    const load = () => {
        setFailed(false);
        api.get<{ sections: InsightData }>('/admin/api/dashboard', { insights: 1, from: stats.range.from, to: stats.range.to, branch_id: stats.branch_id ?? 'all' })
            .then((r) => setData(r.sections))
            .catch(() => setFailed(true));
    };
    const toggle = () => {
        setOpen(!open);
        if (!open && data === null) load();
    };

    return (
        <section aria-label={t('nd.dash.more')}>
            <Button variant="ghost" size="sm" aria-expanded={open} onClick={toggle} icon={<ChevronDown className={open ? 'size-4 rotate-180' : 'size-4'} aria-hidden />} data-testid="dash-more">{t('nd.dash.more')}</Button>
            {open ? (
                <div className="mt-3 flex flex-col gap-4" data-testid="dash-insights">
                    {revenue && activity?.orders ? <OrdersChart activity={activity} total={activity.orders} /> : null}
                    {failed ? <p role="alert" className="flex items-center gap-3 text-[14px] text-danger">{t('common.loadError')}<Button size="sm" onClick={load}>{t('common.retry')}</Button></p>
                        : data === null ? <div className="grid gap-4 xl:grid-cols-2"><Skeleton className="h-60 w-full" /><Skeleton className="h-60 w-full" /></div>
                            : <Charts data={data} />}
                </div>
            ) : null}
        </section>
    );
}

function Charts({ data }: { data: InsightData }) {
    const { t } = useI18n();
    const money = useMoney();
    const compact = useCompactMoney();
    const mix = data.payment_mix ?? [];
    const tests = data.top_tests ?? [];
    const branches = data.branch_compare ?? [];
    const journey = data.funnel ? STAGES.map((k) => ({ label: t(`nd.dash.fn.${k}` as MessageKey), value: data.funnel?.[k] ?? 0 })) : [];
    const withMoney = tests.some((x) => x.revenue !== undefined);
    const ordersKnown = branches.some((b) => b.orders !== undefined);
    const revenueKnown = branches.some((b) => b.revenue !== undefined);
    const method = (m: string) => t(`nd.dash.pay.${m}` as MessageKey);
    const nothing = mix.length === 0 && tests.length === 0 && branches.length === 0 && journey.every((j) => j.value === 0);

    if (nothing) return <p className="text-[14px] text-ink-3">{t('nd.dash.noData')}</p>;
    return (
        <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
            {mix.length > 0 ? (
                <ChartFrame title={t('nd.dash.payMix')} subtitle={t('nd.dash.payMixSub')} table={<DataTable head={[t('nd.dash.payMix'), t('nd.dash.payments'), t('nd.dash.total')]} rows={mix.map((m) => [method(m.method), formatCount(m.count), money(m.amount)])} />}>
                    <Donut slices={mix.map((m) => ({ label: method(m.method), value: Number(m.amount) }))} totalLabel={t('nd.dash.total')} format={money} compact={(v) => compact(String(v))} />
                </ChartFrame>
            ) : null}
            {tests.length > 0 ? (
                <ChartFrame title={t('nd.dash.topTests')} subtitle={t('nd.dash.topTestsSub')} table={<DataTable head={[t('nd.dash.topTests'), t('nd.dash.count'), ...(withMoney ? [t('nd.dash.revenue')] : [])]} rows={tests.map((x) => [x.name, formatCount(x.count), ...(withMoney ? [money(x.revenue)] : [])])} />}>
                    <BarList rows={tests.map((x) => ({ label: x.name, value: x.count }))} format={formatCount} />
                </ChartFrame>
            ) : null}
            {journey.some((j) => j.value > 0) ? (
                <ChartFrame
                    title={t('nd.dash.funnel')}
                    subtitle={data.tat_median ? `${t('nd.dash.tatMedian')}: ${t('nd.dash.hoursUnit', { n: data.tat_median.hours })}` : t('nd.dash.funnelSub')}
                    table={<DataTable head={[t('nd.dash.fn.stage'), t('nd.dash.count')]} rows={journey.map((j) => [j.label, formatCount(j.value)])} />}
                >
                    <BarList rows={journey} format={formatCount} />
                </ChartFrame>
            ) : null}
            {branches.length > 1 ? (
                <ChartFrame title={t('nd.dash.branches')} subtitle={t(revenueKnown ? 'nd.dash.branchesSub' : 'dash.orders')} table={<DataTable head={[t('nd.dash.branch'), ...(ordersKnown ? [t('dash.orders')] : []), ...(revenueKnown ? [t('nd.dash.revenue')] : [])]} rows={branches.map((b) => [b.name, ...(ordersKnown ? [formatCount(b.orders ?? 0)] : []), ...(revenueKnown ? [money(b.revenue)] : [])])} />}>
                    <BarList rows={branches.map((b) => ({ label: b.name, value: revenueKnown ? Number(b.revenue) : (b.orders ?? 0) }))} format={revenueKnown ? money : formatCount} />
                </ChartFrame>
            ) : null}
        </div>
    );
}
