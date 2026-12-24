import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Lock, Unlock } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { CloseShiftSheet, OpenShiftSheet } from '@/components/counter/ShiftBits';
import { MoneyTabs } from '@/components/finance/bits';
import { Badge, Button, Card, Stat } from '@/components/ui';
import { PrintButton, PrintFooter, PrintHeader } from '@/components/print';
import { api } from '@/lib/http';
import { Can } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { methodLabel, statusLabel, useMoney } from '@/lib/counter';
import type { Paginated } from '@/types/shared';
import type { ShiftRow, ShiftSummary } from '@/types/counter';

const ONLY = ['shifts', 'current', 'filters'];
const DEFAULTS = { sort: '-opened_at' };

function Reconciliation({ s }: { s: ShiftSummary }) {
    const { t } = useI18n();
    const money = useMoney();
    return (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-2 text-[14px]" data-testid="reconciliation">
            <dt className="text-ink-3">{t('cn.shift.openingCash')}</dt><dd className="text-end tabular-nums">{money(s.opening_cash)}</dd>
            {Object.entries(s.payments_by_method).map(([m, v]) => <div key={m} className="contents"><dt className="text-ink-3">{t('cn.shift.collected', { method: methodLabel(m) })}</dt><dd className="text-end tabular-nums">{money(v)}</dd></div>)}
            {Object.entries(s.refunds_by_method).map(([m, v]) => <div key={`r${m}`} className="contents"><dt className="text-ink-3">{t('cn.shift.refunded', { method: methodLabel(m) })}</dt><dd className="text-end tabular-nums text-danger"><span className="ltr-iso">-{money(v)}</span></dd></div>)}
            <dt className="font-semibold">{t('cn.shift.expectedCash')}</dt><dd className="text-end font-semibold tabular-nums">{money(s.expected_cash)}</dd>
            {s.counted_cash !== null ? <><dt className="text-ink-3">{t('cn.shift.countedCash')}</dt><dd className="text-end tabular-nums">{money(s.counted_cash)}</dd></> : null}
            {s.variance !== null ? <><dt className="font-semibold">{t('cn.shift.varianceLabel')}</dt><dd className={`text-end font-semibold tabular-nums ${Number(s.variance) === 0 ? 'text-success' : 'text-warning'}`} data-testid="shift-variance">{money(s.variance)}</dd></> : null}
        </dl>
    );
}

/** The drawer as one sum: opening + cash received - cash refunded = what should be in it. Other methods never touch the drawer, so they get one line below. */
function Drawer({ s }: { s: ShiftSummary }) {
    const { t } = useI18n();
    const money = useMoney();
    const other = [
        ...Object.entries(s.payments_by_method).filter(([m]) => m !== 'cash').map(([m, v]) => `${methodLabel(m)} ${money(v)}`),
        ...Object.entries(s.refunds_by_method).filter(([m]) => m !== 'cash').map(([m, v]) => `${t('cn.shift.refunded', { method: methodLabel(m) })} -${money(v)}`),
    ];
    return (
        <>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label={t('fin.shift.drawer')} value={<span className="max-sm:text-[19px]">{money(s.expected_cash)}</span>} />
                <Stat label={t('cn.shift.openingCash')} value={<span className="max-sm:text-[19px]">{money(s.opening_cash)}</span>} />
                <Stat label={t('fin.shift.cashIn')} value={<span className="max-sm:text-[19px]">{money(s.payments_by_method.cash ?? '0')}</span>} />
                <Stat label={t('fin.shift.cashOut')} value={<span className="max-sm:text-[19px]">{money(s.refunds_by_method.cash ?? '0')}</span>} />
            </div>
            {other.length > 0 ? <p className="mt-3 px-1 text-[13.5px] text-ink-2">{t('fin.shift.notCash')}: <span className="font-medium text-ink tabular-nums">{other.join(' · ')}</span></p> : null}
        </>
    );
}

export default function Shifts({ shifts, current }: { shifts: Paginated<ShiftRow>; current: ShiftSummary | null }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [openSheet, setOpenSheet] = useState(false);
    const [closeSheet, setCloseSheet] = useState(false);
    const [detail, setDetail] = useState<ShiftSummary | null>(null);
    const [detailRow, setDetailRow] = useState<ShiftRow | null>(null);
    const detailRef = useRef<HTMLDivElement>(null);
    const reload = () => router.reload();

    const filters: FilterDef[] = [
        { key: 'status', type: 'select', label: t('cn.col.status'), options: [{ value: 'open', label: statusLabel('open') }, { value: 'closed', label: statusLabel('closed') }] },
        { key: 'opened', type: 'dateRange', label: t('cn.shift.opened_at'), fromKey: 'from', toKey: 'to' },
        { key: 'has_variance', type: 'boolean', label: t('cn.shift.hasVariance') },
    ];
    const columns: DataListColumn<ShiftRow>[] = [
        { key: 'opened', header: t('cn.shift.opened_at'), sortKey: 'opened_at', required: true, card: 'title', cell: (s) => <span className="whitespace-nowrap">{formatDate(s.opened_at, true)}</span>, value: (s) => formatDate(s.opened_at, true) },
        { key: 'user', header: t('cn.shift.cashier'), card: 'subtitle', cell: (s) => s.user_name ?? '', value: (s) => s.user_name ?? '' },
        { key: 'status', header: t('cn.col.status'), sortKey: 'status', card: 'badge', cell: (s) => <Badge tone={s.status === 'open' ? 'success' : 'neutral'} dot>{statusLabel(s.status)}</Badge>, value: (s) => statusLabel(s.status) },
        { key: 'closed', header: t('cn.shift.closed_at'), sortKey: 'closed_at', show: 'xl', cell: (s) => (s.closed_at ? <span className="whitespace-nowrap">{formatDate(s.closed_at, true)}</span> : ''), value: (s) => (s.closed_at ? formatDate(s.closed_at, true) : '') },
        { key: 'opening', header: t('cn.shift.openingCash'), align: 'end', show: 'xl', cell: (s) => money(s.opening_cash), value: (s) => s.opening_cash },
        { key: 'expected', header: t('cn.shift.expectedCash'), align: 'end', cell: (s) => (s.expected_cash ? money(s.expected_cash) : ''), value: (s) => s.expected_cash ?? '' },
        { key: 'counted', header: t('cn.shift.countedCash'), align: 'end', cell: (s) => (s.counted_cash ? money(s.counted_cash) : ''), value: (s) => s.counted_cash ?? '' },
        { key: 'variance', header: t('cn.shift.varianceLabel'), sortKey: 'variance', align: 'end', cell: (s) => (s.variance === null ? '' : Number(s.variance) === 0 ? <span className="text-success">{money(s.variance)}</span> : <span className="font-medium text-warning">{money(s.variance)}</span>), value: (s) => s.variance ?? '' },
    ];

    useEffect(() => { if (detail) detailRef.current?.scrollIntoView({ block: 'center' }); }, [detail]);

    return (
        <AppLayout
            title={t('nav.i.shifts')}
            subtitle={current ? t('cn.shift.openSince', { time: formatDate(current.opened_at, true) }) : t('cn.shift.none')}
            actions={current ? (
                <Can perm="shifts.close"><Button variant="primary" icon={<Lock className="size-4" aria-hidden />} onClick={() => setCloseSheet(true)} data-testid="close-shift">{t('cn.shift.close')}</Button></Can>
            ) : (
                <Can perm="shifts.open"><Button variant="primary" icon={<Unlock className="size-4" aria-hidden />} onClick={() => setOpenSheet(true)} data-testid="open-shift">{t('cn.shift.open')}</Button></Can>
            )}
        >
            <MoneyTabs area="shifts" />
            <PrintHeader title={t('cn.tab.shifts')} />
            {current ? <section aria-label={t('cn.shift.mine')} className="mb-5" data-testid="current-shift"><Drawer s={current} /></section> : null}
            {detail ? (
                <div ref={detailRef} className="mb-5 scroll-mt-20"><Card className="p-5 sm:p-6" data-testid="shift-detail">
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="text-[15px] font-semibold">{t('cn.shift.summaryTitle')}</h2>
                            {detailRow ? <p className="text-[13px] text-ink-3">{detailRow.user_name ?? ''} · {formatDate(detailRow.opened_at, true)}</p> : null}
                        </div>
                        <div className="no-print flex gap-2"><PrintButton title={t('cn.shift.summaryTitle')} /><Button onClick={() => { setDetail(null); setDetailRow(null); }}>{t('common.close')}</Button></div>
                    </div>
                    <div className="max-w-xl"><Reconciliation s={detail} /></div>
                </Card><PrintFooter /></div>
            ) : null}
            <div className={detail ? 'no-print' : undefined}>
            <DataList<ShiftRow>
                id="shifts"
                title={t('cn.tab.shifts')}
                list={list}
                rows={shifts.data}
                meta={shifts}
                rowKey={(s) => s.id}
                onRowClick={(s) => { setDetailRow(s); setDetail(null); void api.get<{ data: ShiftSummary }>(`/lab/shifts/${s.id}/summary`).then((r) => setDetail(r.data)); }}
                quickKey="status"
                filters={filters}
                columns={columns}
                emptyTitle={t('cn.shift.empty')}
            />
            </div>
            <OpenShiftSheet open={openSheet} onClose={() => setOpenSheet(false)} onOpened={reload} />
            {current ? <CloseShiftSheet shift={current} open={closeSheet} onClose={() => setCloseSheet(false)} onClosed={(s) => { setDetail(s); setDetailRow(null); reload(); }} /> : null}
        </AppLayout>
    );
}
