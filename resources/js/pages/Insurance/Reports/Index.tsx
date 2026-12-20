import { Download } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Input } from '@/components/ui';
import { PrintButton, PrintFooter, PrintHeader } from '@/components/print';
import { FilterPanel, Money, Rows, Section, type Col } from '@/components/insurance/kit';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Props {
    filters: Record<string, string>;
    status: Record<string, { count: number; billed: string; outstanding: string }>;
    rejections: Array<{ code: string; reason: string; category: string; lines: number; amount: string }>;
    aging: Array<{ insurer_id: string; insurer: string; buckets: Record<string, string>; total: string; claims: number }>;
    turnaround: Array<{ insurer: string; decided: number; avg_days_to_decision: number | null; paid: number; avg_days_to_payment: number | null }>;
    outstanding: Array<{ insurer: string; claims: number; billed: string; paid: string; written_off: string; outstanding: string }>;
}
const BUCKETS = ['0-30', '31-60', '61-90', '90+'];

export default function ReportsIndex({ filters, status, rejections, aging, turnaround, outstanding }: Props) {
    const { t } = useI18n();
    const q = new URLSearchParams(Object.entries(filters).filter(([, v]) => v)).toString();
    const csv = (r: string) => (
        <a className="no-print inline-flex h-8 items-center gap-1 rounded-[10px] px-2.5 text-[13px] text-accent hover:bg-hover" href={`/insurance/reports/${r}/csv${q ? `?${q}` : ''}`} data-testid={`csv-${r}`}><Download className="size-3.5" aria-hidden />CSV</a>
    );
    const st = Object.entries(status).map(([k, v]) => ({ k, ...v }));
    const sc: Col<(typeof st)[number]>[] = [
        { key: 's', header: t('ins.status'), primary: true, cell: (r) => t(`ins.status.${r.k}` as MessageKey) },
        { key: 'c', header: t('ins.sub.claims'), end: true, cell: (r) => r.count },
        { key: 'b', header: t('ins.claim.billed'), end: true, cell: (r) => <Money v={r.billed} /> },
        { key: 'o', header: t('ins.claim.outstanding'), end: true, cell: (r) => <Money v={r.outstanding} /> },
    ];
    const rc: Col<Props['rejections'][number]>[] = [
        { key: 'c', header: t('ins.code'), primary: true, cell: (r) => <bdi dir="ltr">{r.code}</bdi> },
        { key: 'r', header: t('ins.reason'), cell: (r) => r.reason },
        { key: 'k', header: t('ins.category'), cell: (r) => t(`ins.cat.${r.category}` as MessageKey) },
        { key: 'l', header: t('ins.rep.lines'), end: true, cell: (r) => r.lines },
        { key: 'a', header: t('ins.rep.amount'), end: true, cell: (r) => <Money v={r.amount} /> },
    ];
    const ac: Col<Props['aging'][number]>[] = [
        { key: 'i', header: t('ins.insurer'), primary: true, cell: (r) => r.insurer },
        ...BUCKETS.map((b) => ({ key: b, header: t('ins.days', { b }), end: true, cell: (r: Props['aging'][number]) => <Money v={r.buckets[b]} /> })),
        { key: 't', header: t('ins.total.amount'), end: true, cell: (r) => <Money v={r.total} strong /> },
    ];
    const tc: Col<Props['turnaround'][number]>[] = [
        { key: 'i', header: t('ins.insurer'), primary: true, cell: (r) => r.insurer },
        { key: 'd', header: t('ins.rep.decided'), end: true, cell: (r) => r.decided },
        { key: 'dd', header: t('ins.rep.daysDecision'), end: true, cell: (r) => r.avg_days_to_decision ?? '-' },
        { key: 'p', header: t('ins.rep.paid'), end: true, cell: (r) => r.paid },
        { key: 'pd', header: t('ins.rep.daysPayment'), end: true, cell: (r) => r.avg_days_to_payment ?? '-' },
    ];
    const oc: Col<Props['outstanding'][number]>[] = [
        { key: 'i', header: t('ins.insurer'), primary: true, cell: (r) => r.insurer },
        { key: 'c', header: t('ins.sub.claims'), end: true, cell: (r) => r.claims },
        { key: 'b', header: t('ins.claim.billed'), end: true, cell: (r) => <Money v={r.billed} /> },
        { key: 'p', header: t('ins.claim.paid'), end: true, cell: (r) => <Money v={r.paid} /> },
        { key: 'w', header: t('ins.claim.writtenOff'), end: true, cell: (r) => <Money v={r.written_off} /> },
        { key: 'o', header: t('ins.claim.outstanding'), end: true, cell: (r) => <Money v={r.outstanding} strong /> },
    ];
    const active = ['from', 'to', 'as_of'].filter((k) => filters[k]).length;

    return (
        <AppLayout title={t('ins.rep.title')} wide actions={<PrintButton title={t('ins.rep.title')} columns={6} />}>
            <PrintHeader title={t('ins.rep.title')} filters={[{ label: t('ins.from'), value: filters.from || '-' }, { label: t('ins.to'), value: filters.to || '-' }, { label: t('ins.rep.asOf'), value: filters.as_of || '-' }]} />
            <p className="no-print mb-4 max-w-3xl text-[15px] text-ink-2">{t('ins.rep.lead')}</p>
            <FilterPanel url="/insurance/reports" values={filters} active={active}>
                {(set, v) => (<>
                    <Input type="date" label={t('ins.from')} value={v.from ?? ''} onChange={(e) => set('from', e.target.value)} />
                    <Input type="date" label={t('ins.to')} value={v.to ?? ''} onChange={(e) => set('to', e.target.value)} />
                    <Input type="date" label={t('ins.rep.asOf')} hint={t('ins.rep.asOfHint')} value={v.as_of ?? ''} onChange={(e) => set('as_of', e.target.value)} />
                </>)}
            </FilterPanel>
            <Section title={t('ins.rep.status')} action={csv('status')}>{st.length === 0 ? <p className="text-[14px] text-ink-3">{t('ins.rep.none')}</p> : <Rows cols={sc} rows={st} rowKey={(r) => r.k} label={t('ins.rep.status')} />}</Section>
            <Section title={t('ins.rep.outstanding')} action={csv('outstanding')}>{outstanding.length === 0 ? <p className="text-[14px] text-ink-3">{t('ins.rep.none')}</p> : <Rows cols={oc} rows={outstanding} rowKey={(r) => r.insurer} label={t('ins.rep.outstanding')} />}</Section>
            <Section title={t('ins.dash.aging')} action={csv('aging')}>{aging.length === 0 ? <p className="text-[14px] text-ink-3">{t('ins.rep.none')}</p> : <Rows cols={ac} rows={aging} rowKey={(r) => r.insurer_id} label={t('ins.dash.aging')} />}</Section>
            <Section title={t('ins.rep.rejections')} action={csv('rejections')}>{rejections.length === 0 ? <p className="text-[14px] text-ink-3">{t('ins.rep.none')}</p> : <Rows cols={rc} rows={rejections} rowKey={(r) => r.code} label={t('ins.rep.rejections')} />}</Section>
            <Section title={t('ins.rep.turnaround')} action={csv('turnaround')}>{turnaround.length === 0 ? <p className="text-[14px] text-ink-3">{t('ins.rep.none')}</p> : <Rows cols={tc} rows={turnaround} rowKey={(r) => r.insurer} label={t('ins.rep.turnaround')} />}</Section>
            <PrintFooter />
        </AppLayout>
    );
}
