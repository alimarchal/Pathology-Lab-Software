import { Link } from '@inertiajs/react';
import { UserPlus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FlagBadges } from '@/components/counter/CounterBits';
import { Button } from '@/components/ui';
import { Can } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { ageLabel } from '@/lib/counter';
import type { Paginated } from '@/types/shared';
import type { PatientRow } from '@/types/counter';

const ONLY = ['patients', 'filters'];
const DEFAULTS = { sort: '-created_at' };

export default function PatientsIndex({ patients }: { patients: Paginated<PatientRow> }) {
    const { t } = useI18n();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const sexOptions = [{ value: 'male', label: t('patient.male') }, { value: 'female', label: t('patient.female') }, { value: 'other', label: t('patient.other') }];
    const filters: FilterDef[] = [
        { key: 'name', type: 'text', label: t('patient.name') },
        { key: 'mrn', type: 'text', label: 'MRN' },
        { key: 'phone', type: 'text', label: t('patient.phone'), placeholder: '0300-1234567' },
        { key: 'cnic', type: 'text', label: 'CNIC' },
        { key: 'email', type: 'text', label: t('cn.patient.email') },
        { key: 'sex', type: 'select', label: t('patient.sex'), options: sexOptions },
        { key: 'blood_group', type: 'select', label: t('cn.patient.bloodGroup'), options: ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'].map((v) => ({ value: v, label: v })) },
        { key: 'city', type: 'text', label: t('patient.city') },
        { key: 'registered', type: 'dateRange', label: t('cn.patient.registered'), fromKey: 'registered_from', toKey: 'registered_to' },
        { key: 'born', type: 'dateRange', label: t('cn.patient.born'), fromKey: 'born_after', toKey: 'born_before' },
        { key: 'is_vip', type: 'boolean', label: t('cn.flag.vip') },
        { key: 'is_infectious_risk', type: 'boolean', label: t('cn.flag.infectious') },
        { key: 'is_pregnant', type: 'boolean', label: t('cn.flag.pregnant') },
        { key: 'with_orders', type: 'boolean', label: t('cn.patient.withOrders') },
    ];
    const columns: DataListColumn<PatientRow>[] = [
        { key: 'mrn', header: 'MRN', sortKey: 'mrn', required: true, card: 'subtitle', cell: (p) => <span className="ltr-iso tabular-nums">{p.mrn}</span>, value: (p) => p.mrn },
        { key: 'name', header: t('patient.name'), sortKey: 'name', required: true, card: 'title', cell: (p) => <span className="font-medium">{p.name}</span>, value: (p) => p.name },
        { key: 'sex', header: t('patient.sex'), cell: (p) => (p.sex ? t(`patient.${p.sex}`) : ''), value: (p) => p.sex ?? '' },
        { key: 'age', header: t('cn.patient.age'), sortKey: 'dob', cell: (p) => ageLabel(p.dob), value: (p) => ageLabel(p.dob) },
        { key: 'city', header: t('patient.city'), sortKey: 'city', show: 'lg', cell: (p) => p.city ?? '', value: (p) => p.city ?? '' },
        { key: 'flags', header: t('cn.patient.flags'), show: 'lg', card: 'badge', cell: (p) => <span className="flex flex-wrap gap-1"><FlagBadges vip={p.is_vip} infectious={p.is_infectious_risk} pregnant={p.is_pregnant} /></span>, value: (p) => [p.is_vip && 'VIP', p.is_infectious_risk && t('cn.flag.infectious'), p.is_pregnant && t('cn.flag.pregnant')].filter(Boolean).join(', ') },
        { key: 'created', header: t('cn.patient.registered'), sortKey: 'created_at', show: 'xl', cell: (p) => formatDate(p.created_at), value: (p) => formatDate(p.created_at) },
    ];
    return (
        <AppLayout
            title={t('nav.i.patients')}
            wide
            actions={
                <Can perm="patients.create">
                    <Link href="/patients/create" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white shadow-sm hover:brightness-110">
                        <UserPlus className="size-4" aria-hidden />
                        <span className="max-sm:sr-only">{t('cn.patient.register')}</span>
                    </Link>
                </Can>
            }
        >
            <DataList<PatientRow>
                id="patients"
                title={t('nav.i.patients')}
                list={list}
                rows={patients.data}
                meta={patients}
                rowKey={(p) => p.id}
                rowHref={(p) => `/patients/${p.id}`}
                searchKey="name"
                searchPlaceholder={t('cn.patient.searchPh')}
                filters={filters}
                columns={columns}
                emptyTitle={t('cn.patient.empty')}
                emptyDescription={t('cn.patient.emptyDesc')}
                emptyAction={<Can perm="patients.create"><Link href="/patients/create"><Button variant="primary">{t('cn.patient.register')}</Button></Link></Can>}
            />
        </AppLayout>
    );
}
