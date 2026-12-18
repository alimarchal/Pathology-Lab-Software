import { Link, router } from '@inertiajs/react';
import { FileStack } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { EmptyState, Input, Select } from '@/components/ui';
import { Day, FilterPanel, Money, Pager, Rows, Section, StatusBadge, type Col } from '@/components/insurance/kit';
import type { Paginated } from '@/lib/insurance';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Row { id: string; claim_no: string; status: string; service_date: string; submit_by: string | null; billed_amount: string; approved_amount: string | null; paid_amount: string; written_off_amount: string; outstanding: string; insurer: string; patient: string; mrn: string }

export default function ClaimsIndex({ claims, filters, insurers, statuses }: { claims: Paginated<Row>; filters: Record<string, string>; insurers: Array<{ id: string; name: string }>; statuses: string[] }) {
    const { t } = useI18n();
    const active = ['status', 'insurer_id', 'from', 'to', 'q', 'open'].filter((k) => filters[k]).length;
    const cols: Col<Row>[] = [
        { key: 'no', header: t('ins.claim.no'), primary: true, cell: (r) => <Link href={`/insurance/claims/${r.id}`} className="font-medium text-accent hover:underline"><bdi dir="ltr">{r.claim_no}</bdi></Link> },
        { key: 'patient', header: t('ins.patient'), cell: (r) => <span>{r.patient} <span className="text-ink-3">{r.mrn}</span></span> },
        { key: 'insurer', header: t('ins.insurer'), cell: (r) => r.insurer },
        { key: 'date', header: t('ins.claim.service'), cell: (r) => <Day v={r.service_date} /> },
        { key: 'by', header: t('ins.claim.fileBy'), cell: (r) => <Day v={r.submit_by} /> },
        { key: 'billed', header: t('ins.claim.billed'), end: true, cell: (r) => <Money v={r.billed_amount} /> },
        { key: 'paid', header: t('ins.claim.paid'), end: true, cell: (r) => <Money v={r.paid_amount} /> },
        { key: 'out', header: t('ins.claim.outstanding'), end: true, cell: (r) => <Money v={r.outstanding} strong /> },
        { key: 'st', header: t('ins.status'), cell: (r) => <StatusBadge status={r.status} /> },
    ];
    return (
        <AppLayout title={t('ins.claims.title')} wide>
            <p className="mb-4 max-w-3xl text-[15px] text-ink-2">{t('ins.claims.lead')}</p>
            <FilterPanel url="/insurance/claims" values={filters} active={active}>
                {(set, v) => (<>
                    <Input label={t('ins.search')} hint={t('ins.claims.searchHint')} value={v.q ?? ''} onChange={(e) => set('q', e.target.value)} />
                    <Select label={t('ins.status')} value={v.status ?? ''} onChange={(e) => set('status', e.target.value)} options={[{ value: '', label: t('ins.all') }, ...statuses.map((s) => ({ value: s, label: t(`ins.status.${s}` as MessageKey) }))]} />
                    <Select label={t('ins.insurer')} value={v.insurer_id ?? ''} onChange={(e) => set('insurer_id', e.target.value)} options={[{ value: '', label: t('ins.all') }, ...insurers.map((i) => ({ value: i.id, label: i.name }))]} />
                    <Select label={t('ins.claims.onlyOpen')} value={v.open ?? ''} onChange={(e) => set('open', e.target.value)} options={[{ value: '', label: t('ins.all') }, { value: '1', label: t('ins.claims.unpaidOnly') }]} />
                    <Input type="date" label={t('ins.from')} value={v.from ?? ''} onChange={(e) => set('from', e.target.value)} />
                    <Input type="date" label={t('ins.to')} value={v.to ?? ''} onChange={(e) => set('to', e.target.value)} />
                </>)}
            </FilterPanel>
            <Section title={t('ins.claims.title')}>
                {claims.data.length === 0 ? <EmptyState icon={FileStack} title={t('ins.claims.empty')} description={t('ins.claims.emptyHint')} /> : <Rows cols={cols} rows={claims.data} rowKey={(r) => r.id} label={t('ins.claims.title')} onOpen={(r) => router.visit(`/insurance/claims/${r.id}`)} />}
                <Pager page={claims} url="/insurance/claims" query={filters} />
            </Section>
        </AppLayout>
    );
}
