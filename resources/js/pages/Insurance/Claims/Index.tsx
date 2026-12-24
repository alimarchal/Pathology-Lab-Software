import AppLayout from '@/layouts/AppLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Day, Money, StatusBadge } from '@/components/insurance/kit';
import { amount, CLAIM_STAGES, STAGES } from '@/lib/insurance';
import { useFlatList } from '@/lib/listController';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { Paginated } from '@/types/shared';

interface Row { id: string; claim_no: string; status: string; service_date: string; submit_by: string | null; billed_amount: string; approved_amount: string | null; paid_amount: string; written_off_amount: string; outstanding: string; insurer: string; patient: string; mrn: string }

const KEYS = ['q', 'status', 'exact', 'insurer_id', 'open', 'from', 'to'];
const ONLY = ['claims', 'filters'];

export default function ClaimsIndex({ claims, insurers, statuses }: { claims: Paginated<Row>; insurers: Array<{ id: string; name: string }>; statuses: string[] }) {
    const { t } = useI18n();
    const list = useFlatList(KEYS, ONLY);
    const filters: FilterDef[] = [
        { key: 'q', type: 'text', label: t('ins.search') },
        { key: 'status', type: 'select', label: t('ins.status'), options: STAGES.map((s) => ({ value: CLAIM_STAGES[s], label: t(`ins.stage.${s}` as MessageKey) })) },
        { key: 'exact', type: 'select', label: t('ins.claims.exact'), options: statuses.map((s) => ({ value: s, label: t(`ins.status.${s}` as MessageKey) })) },
        { key: 'insurer_id', type: 'select', label: t('ins.insurer'), options: insurers.map((i) => ({ value: i.id, label: i.name })) },
        { key: 'service', type: 'dateRange', label: t('ins.claim.service'), fromKey: 'from', toKey: 'to' },
        { key: 'open', type: 'boolean', label: t('ins.claims.unpaidOnly') },
    ];
    const money = (key: string, header: string, get: (r: Row) => string, strong = false): DataListColumn<Row> => ({ key, header, align: 'end', cell: (r) => <Money v={get(r)} strong={strong} />, value: (r) => amount(get(r)) });
    const columns: DataListColumn<Row>[] = [
        { key: 'no', header: t('ins.claim.no'), required: true, card: 'title', cell: (r) => <bdi dir="ltr" className="font-medium whitespace-nowrap">{r.claim_no}</bdi>, value: (r) => r.claim_no },
        { key: 'patient', header: t('ins.patient'), card: 'subtitle', cell: (r) => <span>{r.patient} <span className="text-ink-3">{r.mrn}</span></span>, value: (r) => `${r.patient} ${r.mrn}` },
        { key: 'insurer', header: t('ins.insurer'), cell: (r) => r.insurer },
        { key: 'date', header: t('ins.claim.service'), show: 'lg', cell: (r) => <Day v={r.service_date} />, value: (r) => formatDate(r.service_date) },
        { key: 'by', header: t('ins.claim.fileBy'), show: 'xl', cell: (r) => <Day v={r.submit_by} />, value: (r) => formatDate(r.submit_by) },
        money('billed', t('ins.claim.billed'), (r) => r.billed_amount),
        { ...money('paid', t('ins.claim.paid'), (r) => r.paid_amount), show: 'lg' },
        money('out', t('ins.claim.outstanding'), (r) => r.outstanding, true),
        { key: 'st', header: t('ins.status'), card: 'badge', cell: (r) => <StatusBadge status={r.status} />, value: (r) => t(`ins.status.${r.status}` as MessageKey) },
    ];
    return (
        <AppLayout title={t('ins.claims.title')}>
            <DataList<Row>
                id="insurance-claims" title={t('ins.claims.title')} list={list} rows={claims.data} meta={claims} rowKey={(r) => r.id} rowHref={(r) => `/insurance/claims/${r.id}`}
                searchKey="q" searchPlaceholder={t('ins.claims.searchHint')} quickKey="status" filters={filters} columns={columns}
                emptyTitle={t('ins.claims.empty')} emptyDescription={t('ins.claims.emptyHint')}
            />
        </AppLayout>
    );
}
