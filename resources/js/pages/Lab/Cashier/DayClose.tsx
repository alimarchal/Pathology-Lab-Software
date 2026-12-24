import { useCallback, useEffect, useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { MoneyTabs, Panel, TH } from '@/components/finance/bits';
import { Badge, controlClass, Skeleton, Stat } from '@/components/ui';
import { PrintButton, PrintFooter, PrintHeader } from '@/components/print';
import { api } from '@/lib/http';
import { cn } from '@/lib/cn';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate, isoDate } from '@/lib/format';
import { methodLabel, statusLabel, useMoney } from '@/lib/counter';
import type { DayClose } from '@/types/counter';

const START = 'px-4 text-start sm:px-6';
const END = 'px-3 text-end last:pe-4 sm:last:pe-6';

/** The day in four numbers, then how it was collected, what was billed and which shifts are closed. */
export default function DayCloseSheet() {
    const { t } = useI18n();
    const { can } = usePermission();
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
        <AppLayout
            title={t('nav.i.day_close')}
            crumbs={[{ label: t('nav.group.money') }, ...(can('shifts.open') ? [{ label: t('nav.i.shifts'), href: '/billing/shifts' }] : []), { label: t('cn.tab.dayClose') }]}
            actions={
                <>
                    <div className="w-40"><input type="date" aria-label={t('cn.dayclose.date')} value={date} max={isoDate(new Date())} onChange={(e) => { if (e.target.value) setDate(e.target.value); }} className={controlClass} /></div>
                    <PrintButton title={`${t('cn.tab.dayClose')} ${date}`} />
                </>
            }
        >
            <MoneyTabs area="shifts" />
            <PrintHeader title={`${t('cn.tab.dayClose')}: ${formatDate(date)}`} />
            {error ? <p role="alert" className="rounded-xl bg-danger-soft px-4 py-3 text-danger">{t('common.loadError')}</p> : null}
            {!data && !error ? <Skeleton className="h-64 w-full" /> : null}
            {data ? (
                <div className="flex flex-col gap-5" data-testid="day-close">
                    {data.open_shifts > 0 ? <p role="alert" className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('cn.dayclose.openShifts', { n: data.open_shifts })}</p> : null}
                    <div className="no-print grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <Stat label={t('cn.dayclose.netCash')} value={<span className="max-sm:text-[19px]" data-testid="net-cash">{money(data.net_cash)}</span>} />
                        <Stat label={t('cn.dayclose.netCollection')} value={<span className="max-sm:text-[19px]" data-testid="net-collection">{money(data.net_collection)}</span>} />
                        <Stat label={t('cn.dayclose.net')} value={<span className="max-sm:text-[19px]">{money(data.invoices.net)}</span>} />
                        <Stat label={t('cn.dayclose.outstanding')} value={<span className={cn('max-sm:text-[19px]', Number(data.invoices.outstanding) > 0 && 'text-danger')}>{money(data.invoices.outstanding)}</span>} />
                    </div>
                    <div className="grid gap-5 lg:grid-cols-2">
                        <Panel title={t('cn.dayclose.collections')}>
                            <table className="print-table w-full text-[14px]">
                                <caption className="sr-only">{t('cn.dayclose.collections')}</caption>
                                <thead><tr><th scope="col" className={cn(TH, START)}>{t('cn.pay.method')}</th><th scope="col" className={cn(TH, END)}>#</th><th scope="col" className={cn(TH, END)}>{t('cn.pay.amount')}</th></tr></thead>
                                <tbody className="divide-y divide-line">
                                    {Object.keys(data.collections_by_method).length + Object.keys(data.refunds_by_method).length === 0 ? <tr><td colSpan={3} className={cn('py-2.5 text-ink-3', START)}>{t('cn.invoice.noPayments')}</td></tr> : null}
                                    {Object.entries(data.collections_by_method).map(([m, v]) => <tr key={m}><td className={cn('py-2', START)}>{methodLabel(m)}</td><td className={cn('py-2 tabular-nums', END)}>{v.count}</td><td className={cn('py-2 tabular-nums', END)}>{money(v.total)}</td></tr>)}
                                    {Object.entries(data.refunds_by_method).map(([m, v]) => <tr key={`r${m}`} className="text-danger"><td className={cn('py-2', START)}>{t('cn.shift.refunded', { method: methodLabel(m) })}</td><td className={cn('py-2 tabular-nums', END)}>{v.count}</td><td className={cn('py-2 tabular-nums', END)}><span className="ltr-iso">-{money(v.total)}</span></td></tr>)}
                                    {/* on screen these two lead the page as tiles; on paper they close the table */}
                                    <tr className="hidden font-semibold print:table-row"><td className={cn('py-2', START)} colSpan={2}>{t('cn.dayclose.netCollection')}</td><td className={cn('py-2 tabular-nums', END)}>{money(data.net_collection)}</td></tr>
                                    <tr className="hidden font-semibold print:table-row"><td className={cn('py-2', START)} colSpan={2}>{t('cn.dayclose.netCash')}</td><td className={cn('py-2 tabular-nums', END)}>{money(data.net_cash)}</td></tr>
                                </tbody>
                            </table>
                        </Panel>
                        <Panel title={t('cn.dayclose.billing')}>
                            <dl className="grid grid-cols-2 gap-y-2 px-4 pt-1 pb-2 text-[14px] sm:px-6">
                                <dt className="text-ink-3">{t('cn.dayclose.invoices')}</dt><dd className="text-end tabular-nums">{data.invoices.count}</dd>
                                <dt className="text-ink-3">{t('cn.dayclose.gross')}</dt><dd className="text-end tabular-nums">{money(data.invoices.gross)}</dd>
                                <dt className="text-ink-3">{t('cn.disc.manual')}</dt><dd className="text-end tabular-nums"><span className="ltr-iso">-{money(data.invoices.discounts)}</span></dd>
                                <dt className="text-ink-3">{t('cn.dayclose.waivers')} ({data.waivers.count})</dt><dd className="text-end tabular-nums"><span className="ltr-iso">-{money(data.waivers.total)}</span></dd>
                                <dt className="hidden font-semibold print:block">{t('cn.dayclose.net')}</dt><dd className="hidden text-end font-semibold tabular-nums print:block">{money(data.invoices.net)}</dd>
                                <dt className="hidden text-ink-3 print:block">{t('cn.dayclose.outstanding')}</dt><dd className="hidden text-end text-danger tabular-nums print:block">{money(data.invoices.outstanding)}</dd>
                            </dl>
                        </Panel>
                    </div>
                    <Panel title={t('cn.dayclose.shifts')}>
                        {data.shifts.length === 0 ? <p className="px-4 py-2 text-[14px] text-ink-3 sm:px-6">{t('cn.shift.empty')}</p> : (
                            <div className="relative overflow-x-auto" tabIndex={0} role="region" aria-label={t('cn.dayclose.shifts')}>
                                <table className="print-table w-full min-w-[560px] text-[14px] print:min-w-0" data-testid="day-shifts">
                                    <caption className="sr-only">{t('cn.dayclose.shifts')}</caption>
                                    <thead><tr><th scope="col" className={cn(TH, START)}>{t('cn.shift.opened_at')}</th><th scope="col" className={cn(TH, 'px-3 text-start')}>{t('cn.col.status')}</th><th scope="col" className={cn(TH, END)}>{t('cn.shift.expectedCash')}</th><th scope="col" className={cn(TH, END)}>{t('cn.shift.countedCash')}</th><th scope="col" className={cn(TH, END)}>{t('cn.shift.varianceLabel')}</th></tr></thead>
                                    <tbody className="divide-y divide-line">
                                        {data.shifts.map((s) => (
                                            <tr key={s.id}>
                                                <td className={cn('py-2', START)}>{formatDate(s.opened_at, true)}</td>
                                                <td className="px-3 py-2"><Badge tone={s.status === 'open' ? 'warning' : 'success'}>{statusLabel(s.status)}</Badge></td>
                                                <td className={cn('py-2 tabular-nums', END)}>{s.expected_cash ? money(s.expected_cash) : ''}</td>
                                                <td className={cn('py-2 tabular-nums', END)}>{s.counted_cash ? money(s.counted_cash) : ''}</td>
                                                <td className={cn('py-2 tabular-nums', END, s.variance && Number(s.variance) !== 0 && 'font-medium text-warning')}>{s.variance ? money(s.variance) : ''}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Panel>
                </div>
            ) : null}
            <PrintFooter />
        </AppLayout>
    );
}
