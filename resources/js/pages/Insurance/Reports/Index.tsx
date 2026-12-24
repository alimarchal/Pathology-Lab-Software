import { useState } from 'react';
import { Download } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Tabs, buttonClass } from '@/components/ui';
import { Money } from '@/components/insurance/kit';
import { amount } from '@/lib/insurance';
import { useFlatList } from '@/lib/listController';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Props {
    status: Record<string, { count: number; billed: string; outstanding: string }>;
    rejections: Array<{ code: string; reason: string; category: string; lines: number; amount: string }>;
    aging: Array<{ insurer_id: string; insurer: string; buckets: Record<string, string>; total: string; claims: number }>;
    turnaround: Array<{ insurer: string; decided: number; avg_days_to_decision: number | null; paid: number; avg_days_to_payment: number | null }>;
    outstanding: Array<{ insurer: string; claims: number; billed: string; paid: string; written_off: string; outstanding: string }>;
}
type Cells = Record<string, string | number | null>;
interface Column { key: string; label: string; money?: boolean; count?: boolean }
type Key = 'status' | 'outstanding' | 'aging' | 'rejections' | 'turnaround';

/** The server narrows two of them by service date and ages the debts up to a day; the other two always cover everything. */
const PERIOD = ['from', 'to'];
const AS_OF = ['as_of'];
const NONE: string[] = [];
const BUCKETS = ['0-30', '31-60', '61-90', '90+'];

/** Five insurer reports in one screen: choose one, narrow the period, print or export it. */
export default function ReportsIndex({ status, rejections, aging, turnaround, outstanding }: Props) {
    const { t } = useI18n();
    const [tab, setTab] = useState<Key>('status');
    const byPeriod = tab === 'status' || tab === 'rejections';
    const list = useFlatList(byPeriod ? PERIOD : tab === 'aging' ? AS_OF : NONE);
    const asOf = list.query.filters.as_of ?? '';
    const insurer: Column = { key: 'insurer', label: t('ins.insurer') };
    const claims: Column = { key: 'claims', label: t('ins.sub.claims'), count: true };
    const billed: Column = { key: 'billed', label: t('ins.claim.billed'), money: true };
    const owed: Column = { key: 'outstanding', label: t('ins.claim.outstanding'), money: true };

    const reports: Record<Key, { title: string; columns: Column[]; rows: Cells[] }> = {
        status: {
            title: t('ins.rep.status'), columns: [{ key: 'status', label: t('ins.status') }, claims, billed, owed],
            rows: Object.entries(status).map(([k, v]) => ({ status: t(`ins.status.${k}` as MessageKey), claims: v.count, billed: v.billed, outstanding: v.outstanding })),
        },
        outstanding: {
            title: t('ins.rep.outstanding'), columns: [insurer, claims, billed, { key: 'paid', label: t('ins.claim.paid'), money: true }, { key: 'written_off', label: t('ins.claim.writtenOff'), money: true }, owed],
            rows: outstanding,
        },
        aging: {
            title: t('ins.dash.aging'), columns: [insurer, ...BUCKETS.map((b) => ({ key: b, label: t('ins.days', { b }), money: true })), { key: 'total', label: t('ins.total.amount'), money: true }],
            rows: aging.map((r) => ({ insurer: r.insurer, ...r.buckets, total: r.total })),
        },
        rejections: {
            title: t('ins.rep.rejections'), columns: [{ key: 'reason', label: t('ins.reason') }, { key: 'code', label: t('ins.code') }, { key: 'category', label: t('ins.category') }, { key: 'lines', label: t('ins.rep.lines'), count: true }, { key: 'amount', label: t('ins.rep.amount'), money: true }],
            rows: rejections.map((r) => ({ ...r, category: t(`ins.cat.${r.category}` as MessageKey) })),
        },
        turnaround: {
            title: t('ins.rep.turnaround'), columns: [insurer, { key: 'decided', label: t('ins.rep.decided'), count: true }, { key: 'avg_days_to_decision', label: t('ins.rep.daysDecision'), count: true }, { key: 'paid', label: t('ins.rep.paid'), count: true }, { key: 'avg_days_to_payment', label: t('ins.rep.daysPayment'), count: true }],
            rows: turnaround,
        },
    };
    const current = reports[tab];
    const columns: DataListColumn<Cells>[] = current.columns.map((c, i) => ({
        key: c.key, header: c.label, align: c.money || c.count ? 'end' : 'start', required: i === 0, card: i === 0 ? 'title' : 'meta',
        cell: (r) => (c.money ? <Money v={r[c.key]} strong={i === current.columns.length - 1} /> : i === 0 ? <span className="font-medium">{r[c.key]}</span> : (r[c.key] ?? '-')),
        value: (r) => (c.money ? amount(r[c.key]) : r[c.key]),
    }));
    const filters: FilterDef[] = byPeriod ? [{ key: 'period', type: 'dateRange', label: t('ins.claim.service'), fromKey: 'from', toKey: 'to' }] : [];
    // the day is chosen beside the title, so the table shows no chip for it
    const table = tab === 'aging' ? { ...list, query: { ...list.query, filters: {} } } : list;
    const qs = new URLSearchParams(list.query.filters).toString();

    return (
        <AppLayout
            title={t('ins.rep.title')}
            actions={
                <>
                    {tab === 'aging' ? <label className="flex items-center gap-2 text-[13px] text-ink-2" title={t('ins.rep.asOfHint')}>{t('ins.rep.asOf')}<input type="date" value={asOf} onChange={(e) => list.setFilters(e.target.value ? { as_of: e.target.value } : {})} className="h-9 rounded-[10px] bg-surface px-3 text-sm text-ink shadow-sm" /></label> : null}
                    <a className={buttonClass()} href={`/insurance/reports/${tab}/csv${qs ? `?${qs}` : ''}`} data-testid={`csv-${tab}`}><Download className="size-4" aria-hidden />{t('ins.rep.export')}</a>
                </>
            }
        >
            <div className="mb-4 [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs items={(Object.keys(reports) as Key[]).map((k) => ({ key: k, label: t(`ins.rep.tab.${k}` as MessageKey) }))} value={tab} onChange={setTab} /></div>
            <DataList<Cells> key={tab} id={`insurance-report-${tab}`} title={asOf ? `${current.title} · ${t('ins.rep.asOf')} ${formatDate(asOf)}` : current.title} list={table} rows={current.rows} meta={null} rowKey={(r) => String(r[current.columns[0]!.key]) + String(r.code ?? '')} filters={filters} columns={columns} emptyTitle={t('ins.rep.none')} />
        </AppLayout>
    );
}
