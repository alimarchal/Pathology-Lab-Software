import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { CheckCheck, PhoneCall } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { useConfirm } from '@/components/form';
import { Badge, Button, Tabs, useToast } from '@/components/ui';
import { PriorityBadge, StatusBadge, TatBadge, useLabError } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { api } from '@/lib/http';
import { itemHref } from '@/lib/lab/links';
import type { WorklistItem } from '@/lib/lab/types';

type Stage = 'to_verify' | 'to_approve';
const DEFAULTS = { sort: 'tat_due_at' };

/** Pathologist / radiologist queue: what waits for verification and sign-off, abnormal and critical lines first, batch-approve the clean ones. */
export default function ApprovalQueue() {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const confirm = useConfirm();
    const { can } = usePermission();
    const initial = useMemo(() => ({ filters: { stage: can('results.approve') ? 'to_approve' : 'to_verify' }, sort: 'tat_due_at', page: 1, perPage: null, include: [] as string[] }), [can]);
    const list = useFetchList<WorklistItem>('/lab/worklist', { dataKey: 'items', defaults: DEFAULTS, initialQuery: initial });
    const [departments, setDepartments] = useState<Array<{ id: string; name: string }>>([]);
    const [pendingCalls, setPendingCalls] = useState(0);
    const stage: Stage = list.query.filters.stage === 'to_verify' ? 'to_verify' : 'to_approve';

    const loadSide = useCallback(() => {
        api.get<{ departments: Array<{ id: string; name: string }> }>('/lab/worklist', { per_page: 1 }).then((r) => setDepartments(r.departments)).catch(() => undefined);
        api.get<{ results: { total: number } }>('/lab/results', { 'filter[pending_critical_call]': 1, per_page: 1 }).then((r) => setPendingCalls(r.results.total)).catch(() => undefined);
    }, []);
    useEffect(loadSide, [loadSide]);

    const setStage = (s: Stage) => list.setFilters({ ...list.query.filters, stage: s });
    const clean = list.rows.filter((r) => r.kind === 'lab' && Number(r.abnormal_count) === 0 && Number(r.critical_count) === 0);

    const act = async (rows: WorklistItem[], kind: 'verify' | 'approve') => {
        const byOrder = new Map<string, string[]>();
        for (const r of rows) byOrder.set(r.order_id, [...(byOrder.get(r.order_id) ?? []), r.id]);
        let done = 0;
        const reasons = new Set<string>();
        for (const [orderId, ids] of byOrder) {
            try {
                const res = await api.post<{ data: { verified?: number; approved?: number; skipped: Array<{ reason: string }> } }>(`/lab/orders/${orderId}/results/${kind}`, { order_item_ids: ids });
                done += res.data.verified ?? res.data.approved ?? 0;
                res.data.skipped.forEach((s) => reasons.add(s.reason));
            } catch (e) {
                reasons.add(err(e));
            }
        }
        if (done > 0) toast.success(t(kind === 'verify' ? 'lab.sheet.verified' : 'lab.sheet.approved', { n: done }));
        if (reasons.size) toast.error([...reasons].map((r) => { const k = `lab.err.${r}` as 'lab.err.self_approval'; const v = t(k); return v === k ? r : v; }).join(' · '));
        list.reload();
        loadSide();
    };

    const batch = async () => {
        const kind = stage === 'to_verify' ? 'verify' : 'approve';
        const r = await confirm({ title: t('lab.queue.batchTitle', { n: clean.length }), description: t('lab.queue.batchDesc'), confirmLabel: t(kind === 'verify' ? 'lab.sheet.verify' : 'lab.sheet.approve') });
        if (r.confirmed) await act(clean, kind);
    };

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'patient_name', type: 'text', label: t('lab.f.patient') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'department_id', type: 'select', label: t('lab.f.department'), options: [{ value: '', label: t('lab.f.any') }, ...departments.map((d) => ({ value: d.id, label: d.name }))] },
        { key: 'priority', type: 'select', label: t('lab.f.priority'), options: [{ value: '', label: t('lab.f.any') }, ...(['routine', 'urgent', 'stat'] as const).map((p) => ({ value: p, label: t(`lab.priority.${p}`) }))] },
        { key: 'overdue', type: 'boolean', label: t('lab.f.overdue') },
        { key: 'stage', type: 'select', label: t('lab.f.stage'), options: [{ value: 'to_verify', label: t('lab.stage.to_verify') }, { value: 'to_approve', label: t('lab.stage.to_approve') }] },
    ], [t, departments]);

    const columns = useMemo<DataListColumn<WorklistItem>[]>(() => [
        { key: 'priority', header: t('lab.f.priority'), sortKey: 'priority', card: 'badge', cell: (i) => <PriorityBadge priority={i.priority} />, value: (i) => i.priority },
        { key: 'patient', header: t('lab.f.patient'), sortKey: 'patient_name', required: true, card: 'title', cell: (i) => <span className="font-medium">{i.patient_name}</span>, value: (i) => i.patient_name },
        { key: 'order', header: t('lab.f.orderNo'), card: 'subtitle', cell: (i) => <span className="ltr-iso">{i.order_no}</span>, value: (i) => i.order_no },
        { key: 'test', header: t('lab.f.test'), required: true, cell: (i) => i.test_name, value: (i) => i.test_name, printWidth: 3 },
        { key: 'status', header: t('lab.f.status'), cell: (i) => <StatusBadge status={i.status} />, value: (i) => i.status },
        { key: 'flags', header: t('lab.col.flag'), cell: (i) => (Number(i.critical_count) > 0 ? <Badge tone="danger" dot>{t('lab.sheet.criticalN', { n: Number(i.critical_count) })}</Badge> : Number(i.abnormal_count) > 0 ? <Badge tone="warning">{t('lab.sheet.abnormal', { n: Number(i.abnormal_count) })}</Badge> : <Badge tone="success">{t('lab.queue.allNormal')}</Badge>), value: (i) => `${Number(i.critical_count)}/${Number(i.abnormal_count)}` },
        { key: 'tat', header: t('lab.f.tat'), sortKey: 'tat_due_at', cell: (i) => <TatBadge due={i.tat_due_at} overdue={i.tat_overdue} />, value: (i) => i.tat_due_at ?? '' },
        {
            key: 'actions', header: t('lab.f.actions'), align: 'end', required: true, value: () => '',
            cell: (i) => (
                <span className="no-print inline-flex gap-1.5" onClick={(e) => e.stopPropagation()}>
                    <Link href={itemHref(i)} className="inline-flex h-8 items-center rounded-[10px] bg-surface px-3 text-[13px] font-medium text-ink shadow-sm hover:bg-hover">{t('lab.queue.review')}</Link>
                </span>
            ),
        },
    ], [t]);

    return (
        <AppLayout title={t('nav.i.approvals')} wide>
            {pendingCalls > 0 ? (
                <Link href="/lab/results?filter[pending_critical_call]=1" className="mb-4 flex items-center gap-2 rounded-xl bg-danger-soft px-4 py-3 text-[14px] font-semibold text-danger" data-testid="critical-banner">
                    <PhoneCall className="size-4" aria-hidden />{t('lab.queue.criticalBanner', { n: pendingCalls })}
                </Link>
            ) : null}
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Tabs items={[{ key: 'to_verify', label: t('lab.stage.to_verify') }, { key: 'to_approve', label: t('lab.stage.to_approve') }]} value={stage} onChange={setStage} />
                {clean.length > 0 && (stage === 'to_verify' ? can('results.verify') : can('results.approve')) ? (
                    <Button variant="primary" icon={<CheckCheck className="size-4" aria-hidden />} onClick={() => void batch()} data-testid="batch-approve">{t('lab.queue.batch', { n: clean.length })}</Button>
                ) : null}
            </div>
            <DataList<WorklistItem> id="approval-queue" title={t('nav.i.approvals')} list={list} rows={list.rows} meta={list.meta} rowKey={(i) => i.id} rowHref={itemHref} searchKey="patient_name" filters={filters} columns={columns} error={list.error?.message} emptyTitle={t('lab.queue.empty')} />
        </AppLayout>
    );
}
