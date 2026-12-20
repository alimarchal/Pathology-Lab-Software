import { useCallback, useEffect, useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { BillingTabs } from '@/components/counter/CounterBits';
import { Badge, Card, Skeleton } from '@/components/ui';
import { DateField } from '@/components/form';
import { PrintButton, PrintFooter, PrintHeader } from '@/components/print';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { formatDate, isoDate } from '@/lib/format';
import { methodLabel, statusLabel, useMoney } from '@/lib/counter';
import type { DayClose } from '@/types/counter';

export default function DayCloseSheet() {
    const { t } = useI18n();
    const money = useMoney();
    const [date, setDate] = useState(isoDate(new Date()));
    const [data, setData] = useState<DayClose | null>(null);
    const [error, setError] = useState(false);
    const load = useCallback(() => {
        setData(null);
        setError(false);
        api.get<{ data: DayClose }>('/lab/day-close', { date }).then((r) => setData(r.data)).catch(() => setError(true));
    }, [date]);
    useEffect(load, [load]);

    return (
        <AppLayout title={t('nav.i.day_close')} wide actions={<span className="no-print"><PrintButton title={`${t('cn.tab.dayClose')} ${date}`} /></span>}>
            <BillingTabs />
            <PrintHeader title={`${t('cn.tab.dayClose')}: ${formatDate(date)}`} />
            <div className="no-print mb-4 max-w-xs"><DateField label={t('cn.dayclose.date')} value={date} onChange={setDate} max={isoDate(new Date())} /></div>
            {error ? <p role="alert" className="rounded-xl bg-danger-soft px-4 py-3 text-danger print:text-black">{t('common.loadError')}</p> : null}
            {!data && !error ? <Skeleton className="h-64 w-full" /> : null}
            {data ? (
                <div className="grid gap-5 lg:grid-cols-2" data-testid="day-close">
                    <Card className="p-5 sm:p-6">
                        <h2 className="mb-3 text-[15px] font-semibold">{t('cn.dayclose.collections')}</h2>
                        <table className="print-table w-full text-[14px]">
                            <caption className="sr-only">{t('cn.dayclose.collections')}</caption>
                            <thead><tr className="text-start text-xs text-ink-3"><th className="py-1 text-start font-medium">{t('cn.pay.method')}</th><th className="py-1 text-end font-medium">#</th><th className="py-1 text-end font-medium">{t('cn.pay.amount')}</th></tr></thead>
                            <tbody>
                                {Object.entries(data.collections_by_method).map(([m, v]) => <tr key={m} className="border-t border-line"><td className="py-2">{methodLabel(m)}</td><td className="py-2 text-end tabular-nums">{v.count}</td><td className="py-2 text-end tabular-nums">{money(v.total)}</td></tr>)}
                                {Object.entries(data.refunds_by_method).map(([m, v]) => <tr key={`r${m}`} className="border-t border-line text-danger print:text-black"><td className="py-2">{t('cn.shift.refunded', { method: methodLabel(m) })}</td><td className="py-2 text-end tabular-nums">{v.count}</td><td className="py-2 text-end tabular-nums">-{money(v.total)}</td></tr>)}
                                <tr className="border-t border-line-strong font-semibold"><td className="py-2" colSpan={2}>{t('cn.dayclose.netCollection')}</td><td className="py-2 text-end tabular-nums" data-testid="net-collection">{money(data.net_collection)}</td></tr>
                                <tr className="font-semibold"><td className="py-2" colSpan={2}>{t('cn.dayclose.netCash')}</td><td className="py-2 text-end tabular-nums" data-testid="net-cash">{money(data.net_cash)}</td></tr>
                            </tbody>
                        </table>
                    </Card>
                    <Card className="p-5 sm:p-6">
                        <h2 className="mb-3 text-[15px] font-semibold">{t('cn.dayclose.billing')}</h2>
                        <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-[14px]">
                            <dt className="text-ink-3">{t('cn.dayclose.invoices')}</dt><dd className="text-end tabular-nums">{data.invoices.count}</dd>
                            <dt className="text-ink-3">{t('cn.dayclose.gross')}</dt><dd className="text-end tabular-nums">{money(data.invoices.gross)}</dd>
                            <dt className="text-ink-3">{t('cn.disc.manual')}</dt><dd className="text-end tabular-nums">-{money(data.invoices.discounts)}</dd>
                            <dt className="text-ink-3">{t('cn.dayclose.waivers')} ({data.waivers.count})</dt><dd className="text-end tabular-nums">-{money(data.waivers.total)}</dd>
                            <dt className="font-semibold">{t('cn.dayclose.net')}</dt><dd className="text-end font-semibold tabular-nums">{money(data.invoices.net)}</dd>
                            <dt className="text-ink-3">{t('cn.dayclose.outstanding')}</dt><dd className="text-end tabular-nums text-danger print:text-black">{money(data.invoices.outstanding)}</dd>
                        </dl>
                        {data.open_shifts > 0 ? <p role="alert" className="mt-4 rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('cn.dayclose.openShifts', { n: data.open_shifts })}</p> : null}
                    </Card>
                    <Card className="p-5 sm:p-6 lg:col-span-2">
                        <h2 className="mb-3 text-[15px] font-semibold">{t('cn.dayclose.shifts')}</h2>
                        {data.shifts.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.shift.empty')}</p> : (
                            <table className="print-table w-full text-[14px]" data-testid="day-shifts">
                                <thead><tr className="text-xs text-ink-3"><th className="py-1 text-start font-medium">{t('cn.shift.opened_at')}</th><th className="py-1 text-start font-medium">{t('cn.col.status')}</th><th className="py-1 text-end font-medium">{t('cn.shift.expectedCash')}</th><th className="py-1 text-end font-medium">{t('cn.shift.countedCash')}</th><th className="py-1 text-end font-medium">{t('cn.shift.varianceLabel')}</th></tr></thead>
                                <tbody>
                                    {data.shifts.map((s) => (
                                        <tr key={s.id} className="border-t border-line">
                                            <td className="py-2">{formatDate(s.opened_at, true)}</td>
                                            <td className="py-2"><Badge tone={s.status === 'open' ? 'warning' : 'success'}>{statusLabel(s.status)}</Badge></td>
                                            <td className="py-2 text-end tabular-nums">{s.expected_cash ? money(s.expected_cash) : ''}</td>
                                            <td className="py-2 text-end tabular-nums">{s.counted_cash ? money(s.counted_cash) : ''}</td>
                                            <td className={`py-2 text-end tabular-nums ${s.variance && Number(s.variance) !== 0 ? 'font-medium text-warning' : ''}`}>{s.variance ? money(s.variance) : ''}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                    </Card>
                </div>
            ) : null}
        <PrintFooter />
        </AppLayout>
    );
}
