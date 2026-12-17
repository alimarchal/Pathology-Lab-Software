import { useMemo } from 'react';
import { ClipboardList } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Tabs } from '@/components/ui';
import { PriorityBadge, StatusBadge, TatBadge } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';
import { itemHref } from '@/lib/lab/links';
import type { WorklistItem } from '@/lib/lab/types';

interface Props {
    items: Paginated<WorklistItem>;
    departments: Array<{ id: string; name: string }>;
}

const STAGES = ['to_collect', 'to_enter', 'to_verify', 'to_approve', 'done', 'all'] as const;
type Stage = (typeof STAGES)[number];
const ONLY = ['items'];
const DEFAULTS = { sort: 'tat_due_at' };

export default function Worklist({ items, departments }: Props) {
    const { t } = useI18n();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const stage = (STAGES as readonly string[]).includes(list.query.filters.stage ?? '') ? (list.query.filters.stage as Stage) : 'all';

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'patient_name', type: 'text', label: t('lab.f.patient'), placeholder: t('lab.f.patientPh') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'mrn', type: 'text', label: t('lab.f.mrn') },
        { key: 'department_id', type: 'select', label: t('lab.f.department'), options: [{ value: '', label: t('lab.f.any') }, ...departments.map((d) => ({ value: d.id, label: d.name }))] },
        { key: 'priority', type: 'select', label: t('lab.f.priority'), options: [{ value: '', label: t('lab.f.any') }, ...(['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: t(`lab.priority.${p}`) }))] },
        { key: 'kind', type: 'select', label: t('lab.f.kind'), options: [{ value: '', label: t('lab.f.any') }, { value: 'lab', label: t('lab.kind.lab') }, { value: 'imaging', label: t('lab.kind.imaging') }, { value: 'narrative', label: t('lab.kind.narrative') }] },
        { key: 'modality', type: 'select', label: t('lab.f.modality'), options: [{ value: '', label: t('lab.f.any') }, ...['ultrasound', 'xray', 'ecg', 'echo', 'doppler', 'histopathology', 'cytology'].map((m) => ({ value: m, label: t(`lab.modality.${m}` as 'lab.modality.xray') }))] },
        { key: 'overdue', type: 'boolean', label: t('lab.f.overdue'), trueLabel: t('lab.f.overdueOnly') },
        { key: 'date', type: 'dateRange', label: t('lab.f.ordered'), fromKey: 'from', toKey: 'to' },
    ], [t, departments]);

    const columns = useMemo<DataListColumn<WorklistItem>[]>(() => [
        { key: 'priority', header: t('lab.f.priority'), sortKey: 'priority', card: 'badge', cell: (i) => <PriorityBadge priority={i.priority} />, value: (i) => i.priority },
        { key: 'patient', header: t('lab.f.patient'), sortKey: 'patient_name', required: true, card: 'title', cell: (i) => <span className="font-medium">{i.patient_name}</span>, value: (i) => i.patient_name },
        { key: 'mrn', header: t('lab.f.mrn'), card: 'subtitle', cell: (i) => <span className="ltr-iso">{i.patient_mrn}</span>, value: (i) => i.patient_mrn },
        { key: 'order', header: t('lab.f.orderNo'), sortKey: 'order_no', cell: (i) => <span><span className="ltr-iso">{i.order_no}</span>{i.referred_in ? <span className="ms-1.5"><Badge tone="accent">{t('xfer.referredIn', { branch: i.ordering_branch ?? '' })}</Badge></span> : null}</span>, value: (i) => i.order_no },
        { key: 'test', header: t('lab.f.test'), required: true, cell: (i) => <span>{i.test_name}{i.modality ? <span className="ms-1 text-ink-3">· {t(`lab.modality.${i.modality}` as 'lab.modality.xray')}</span> : null}</span>, value: (i) => i.test_name, printWidth: 3 },
        { key: 'department', header: t('lab.f.department'), show: 'lg', cell: (i) => i.department, value: (i) => i.department },
        { key: 'status', header: t('lab.f.status'), sortKey: 'status', cell: (i) => <StatusBadge status={i.status} />, value: (i) => i.status },
        { key: 'flags', header: t('lab.col.flag'), show: 'lg', cell: (i) => (Number(i.critical_count) > 0 ? <Badge tone="danger" dot>{t('lab.sheet.criticalN', { n: Number(i.critical_count) })}</Badge> : Number(i.abnormal_count) > 0 ? <Badge tone="warning">{t('lab.sheet.abnormal', { n: Number(i.abnormal_count) })}</Badge> : <span className="text-ink-3">–</span>), value: (i) => `${Number(i.critical_count)}/${Number(i.abnormal_count)}` },
        { key: 'ordered', header: t('lab.f.ordered'), sortKey: 'ordered_at', show: 'xl', cell: (i) => formatDate(i.ordered_at, true), value: (i) => formatDate(i.ordered_at, true) },
        { key: 'tat', header: t('lab.f.tat'), sortKey: 'tat_due_at', card: 'badge', cell: (i) => <TatBadge due={i.tat_due_at} overdue={i.tat_overdue} done={i.status === 'approved'} />, value: (i) => (i.tat_due_at ? formatDate(i.tat_due_at, true) : '') },
    ], [t]);

    const setStage = (s: Stage) => {
        const next = { ...list.query.filters };
        if (s === 'all') delete next.stage;
        else next.stage = s;
        list.setFilters(next);
    };

    return (
        <AppLayout title={t('lab.worklist.title')} wide>
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Tabs items={STAGES.map((s) => ({ key: s, label: t(`lab.stage.${s}`) }))} value={stage} onChange={setStage} />
            </div>
            <DataList<WorklistItem>
                id="worklist" title={t('lab.worklist.title')} list={list} rows={items.data} meta={items} rowKey={(i) => i.id} rowHref={itemHref}
                searchKey="patient_name" searchPlaceholder={t('lab.f.patientPh')} filters={filters} columns={columns}
                emptyTitle={t('lab.worklist.empty')} emptyDescription={t('lab.worklist.emptyHint')} emptyAction={<ClipboardList className="size-5 text-ink-3" aria-hidden />}
            />
        </AppLayout>
    );
}
