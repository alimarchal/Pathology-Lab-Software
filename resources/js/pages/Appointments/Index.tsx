import { ListChecks, UserRound } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { endpointLoader, referrerLoader, testLoader } from '@/components/form';
import { AptStatusBadge, AptTabs } from '@/components/appointments/AptBits';
import { Avatar, Badge } from '@/components/ui';
import { APT_SOURCES, APT_STATUSES, APT_TYPES, type AptResource, type AptRow } from '@/types/appointments';
import { aptSource, aptStatus, aptType, dayLabel, hm, useAptRefresh } from '@/lib/appointments';
import { useMoney } from '@/lib/counter';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { Paginated } from '@/types/shared';

const ONLY = ['appointments', 'filters'];
const DEFAULTS = { sort: 'appointment_date' };
const centreLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/collection-centres/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const corporateLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/corporate-clients/search', (r) => ({ value: r.id, label: r.name, description: r.code }));

export default function AppointmentsIndex({ appointments, resources }: { appointments: Paginated<AptRow>; resources: AptResource[] }) {
    const { t } = useI18n();
    const money = useMoney();
    const { can } = usePermission();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    useAptRefresh(ONLY);
    const filters: FilterDef[] = [
        { key: 'patient_name', type: 'text', label: t('cn.order.patient') },
        { key: 'appointment_no', type: 'text', label: t('apt.col.no') },
        { key: 'mrn', type: 'text', label: 'MRN' },
        { key: 'date', type: 'dateRange', label: t('apt.field.date'), fromKey: 'from', toKey: 'to' },
        { key: 'status', type: 'multiselect', label: t('cn.col.status'), options: APT_STATUSES.map((s) => ({ value: s, label: aptStatus(s) })) },
        { key: 'type', type: 'select', label: t('apt.col.type'), options: APT_TYPES.map((s) => ({ value: s, label: aptType(s) })) },
        { key: 'source', type: 'select', label: t('apt.field.source'), options: APT_SOURCES.map((s) => ({ value: s, label: aptSource(s) })) },
        { key: 'resource_id', type: 'select', label: t('apt.col.resource'), options: resources.map((r) => ({ value: r.id, label: r.name })) },
        { key: 'city', type: 'text', label: t('patient.city') },
        { key: 'referrer_id', type: 'async', label: t('cn.order.referrer'), loader: referrerLoader },
        { key: 'collection_centre_id', type: 'async', label: t('cn.order.centre'), loader: centreLoader },
        { key: 'corporate_client_id', type: 'async', label: t('cn.order.corporate'), loader: corporateLoader },
        { key: 'test_id', type: 'async', label: t('cn.order.test'), loader: testLoader },
        { key: 'today', type: 'boolean', label: t('apt.today') },
        { key: 'open', type: 'boolean', label: t('apt.openOnly') },
        { key: 'has_order', type: 'boolean', label: t('apt.hasOrder') },
        { key: 'has_advance', type: 'boolean', label: t('apt.hasAdvance') },
    ];
    const columns: DataListColumn<AptRow>[] = [
        { key: 'when', header: t('apt.col.when'), sortKey: 'appointment_date', required: true, card: 'title', cell: (a) => <span className="whitespace-nowrap"><span className="block font-medium">{dayLabel(a.appointment_date)}</span><span className="ltr-iso block text-[13px] text-ink-2 tabular-nums">{hm(a.slot_start)}-{hm(a.slot_end)}</span></span>, value: (a) => `${a.appointment_date} ${hm(a.slot_start)}` },
        { key: 'patient', header: t('cn.order.patient'), sortKey: 'patient_name', required: true, card: 'subtitle', cell: (a) => <span className="flex items-center gap-3"><Avatar name={a.patient_name} /><span className="min-w-0 whitespace-nowrap"><span className="block">{a.patient_name}</span><span className="ltr-iso block text-[12.5px] text-ink-3">{a.patient_mrn}</span></span></span>, value: (a) => `${a.patient_name} (${a.patient_mrn})` },
        { key: 'status', header: t('cn.col.status'), sortKey: 'status', card: 'badge', cell: (a) => <AptStatusBadge status={a.status} />, value: (a) => aptStatus(a.status) },
        { key: 'type', header: t('apt.col.type'), sortKey: 'type', show: 'xl', cell: (a) => <span>{aptType(a.type)}{a.resource_name ? <span className="block text-[13px] text-ink-2">{a.resource_name}</span> : null}</span>, value: (a) => aptType(a.type) },
        { key: 'no', header: t('apt.col.no'), sortKey: 'appointment_no', show: 'xl', cell: (a) => <span className="ltr-iso whitespace-nowrap tabular-nums">{a.appointment_no}</span>, value: (a) => a.appointment_no },
        { key: 'tests', header: t('apt.col.tests'), defaultHidden: true, align: 'end', cell: (a) => (a.item_count > 0 ? a.item_count : ''), value: (a) => a.item_count },
        { key: 'total', header: t('apt.col.estimate'), sortKey: 'estimated_total', align: 'end', cell: (a) => (Number(a.estimated_total) > 0 ? money(a.estimated_total) : ''), value: (a) => a.estimated_total },
        { key: 'advance', header: t('apt.field.advance'), align: 'end', defaultHidden: true, cell: (a) => (Number(a.advance_amount) > 0 ? money(a.advance_amount) : ''), value: (a) => a.advance_amount },
        { key: 'order', header: t('apt.col.order'), show: 'xl', cell: (a) => (a.order_id ? <Badge tone="success">{t('apt.converted')}</Badge> : ''), value: (a) => (a.order_id ? '1' : '') },
        { key: 'city', header: t('patient.city'), defaultHidden: true, cell: (a) => a.city ?? '', value: (a) => a.city ?? '' },
    ];
    return (
        <AppLayout title={t('nav.i.appointments')}>
            <AptTabs current="list" />
            <DataList<AptRow>
                id="appointments"
                title={t('nav.i.appointments')}
                list={list}
                rows={appointments.data}
                meta={appointments}
                rowKey={(a) => a.id}
                rowHref={(a) => `/appointments/${a.id}`}
                rowActions={(a) => [
                    { key: 'patient', label: t('cn.order.openPatient'), icon: <UserRound className="size-4 text-ink-3" aria-hidden />, href: `/patients/${a.patient_id}`, hidden: !can('patients.view') },
                    { key: 'order', label: t('apt.openOrder'), icon: <ListChecks className="size-4 text-ink-3" aria-hidden />, href: `/orders/${a.order_id}`, hidden: !a.order_id || !can('orders.view') },
                ]}
                quickKey="type"
                searchKey="patient_name"
                searchPlaceholder={t('apt.searchPh')}
                filters={filters}
                columns={columns}
                emptyTitle={t('apt.empty')}
                emptyDescription={t('apt.emptyDesc')}
            />
        </AppLayout>
    );
}
