import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { CheckCheck, ClipboardList, FileText, PhoneCall, ScanSearch } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, parseQuery, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { useConfirm } from '@/components/form';
import { Badge, Button, Tabs, useToast } from '@/components/ui';
import { PriorityBadge, TatBadge, useLabError } from '@/components/lab/badges';
import { useFixedFilters } from '@/components/lab/useFixedFilters';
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
    // the address keeps the person's stage and filters; without one, start where this person's work is
    const [initial] = useState(() => {
        const q = parseQuery(window.location.search, DEFAULTS);
        return { ...q, filters: { ...q.filters, stage: q.filters.stage ?? (can('results.approve') ? 'to_approve' : 'to_verify') } };
    });
    const all = useFetchList<WorklistItem>('/lab/worklist', { dataKey: 'items', defaults: DEFAULTS, initialQuery: initial });
    const [departments, setDepartments] = useState<Array<{ id: string; name: string }>>([]);
    const [pendingCalls, setPendingCalls] = useState(0);
    const stage: Stage = all.query.filters.stage === 'to_verify' ? 'to_verify' : 'to_approve';
    const list = useFixedFilters(all, { stage });

    const loadSide = useCallback(() => {
        api.get<{ departments: Array<{ id: string; name: string }> }>('/lab/worklist', { per_page: 1 }).then((r) => setDepartments(r.departments)).catch(() => undefined);
        api.get<{ results: { total: number } }>('/lab/results', { 'filter[pending_critical_call]': 1, per_page: 1 }).then((r) => setPendingCalls(r.results.total)).catch(() => undefined);
    }, []);
    useEffect(loadSide, [loadSide]);

    const setStage = (s: Stage) => all.setFilters({ ...all.query.filters, stage: s });
    const mayAct = stage === 'to_verify' ? can('results.verify') : can('results.approve');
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
    ], [t, departments]);

    const columns = useMemo<DataListColumn<WorklistItem>[]>(() => [
        { key: 'patient', header: t('lab.f.patient'), sortKey: 'patient_name', required: true, card: 'title', cell: (i) => <span className="font-medium">{i.patient_name}</span>, value: (i) => i.patient_name },
        { key: 'order', header: t('lab.f.orderNo'), card: 'subtitle', cell: (i) => <span className="ltr-iso whitespace-nowrap">{i.order_no}</span>, value: (i) => i.order_no },
        { key: 'test', header: t('lab.f.test'), required: true, cell: (i) => i.test_name, value: (i) => i.test_name, printWidth: 3 },
        { key: 'priority', header: t('lab.f.priority'), sortKey: 'priority', card: 'badge', cell: (i) => <PriorityBadge priority={i.priority} />, value: (i) => t(`lab.priority.${i.priority}` as 'lab.priority.stat') },
        { key: 'department', header: t('lab.f.department'), show: 'xl', cell: (i) => i.department, value: (i) => i.department },
        { key: 'flags', header: t('lab.col.flag'), cell: (i) => (Number(i.critical_count) > 0 ? <Badge tone="danger" dot>{t('lab.sheet.criticalN', { n: Number(i.critical_count) })}</Badge> : Number(i.abnormal_count) > 0 ? <Badge tone="warning">{t('lab.sheet.abnormal', { n: Number(i.abnormal_count) })}</Badge> : <Badge tone="success">{t('lab.queue.allNormal')}</Badge>), value: (i) => `${Number(i.critical_count)}/${Number(i.abnormal_count)}` },
        { key: 'tat', header: t('lab.f.tat'), sortKey: 'tat_due_at', cell: (i) => <TatBadge due={i.tat_due_at} overdue={i.tat_overdue} />, value: (i) => i.tat_due_at ?? '' },
    ], [t]);

    return (
        <AppLayout
            title={t('nav.i.approvals')}
            actions={clean.length > 0 && mayAct ? (
                <Button variant="primary" icon={<CheckCheck className="size-4" aria-hidden />} onClick={() => void batch()} data-testid="batch-approve">{t(stage === 'to_verify' ? 'lab.queue.batchVerify' : 'lab.queue.batch', { n: clean.length })}</Button>
            ) : null}
        >
            {pendingCalls > 0 ? (
                <Link href="/lab/results?filter[pending_critical_call]=1" className="mb-4 flex items-center gap-2 rounded-xl bg-danger-soft px-4 py-2.5 text-[14px] font-semibold text-danger hover:underline" data-testid="critical-banner">
                    <PhoneCall className="size-4 shrink-0" aria-hidden />{t('lab.queue.criticalBanner', { n: pendingCalls })}
                </Link>
            ) : null}
            <div className="mb-4">
                <Tabs items={[{ key: 'to_verify', label: t('lab.stage.to_verify') }, { key: 'to_approve', label: t('lab.stage.to_approve') }]} value={stage} onChange={setStage} />
            </div>
            <DataList<WorklistItem>
                id="approval-queue" title={t('nav.i.approvals')} list={list} rows={list.rows} meta={list.meta} rowKey={(i) => i.id} rowHref={itemHref}
                rowActions={(i) => [
                    { key: 'review', label: t('lab.queue.review'), icon: <ScanSearch className="size-4 text-ink-3" aria-hidden />, href: itemHref(i) },
                    { key: 'preview', label: t('lab.sheet.preview'), icon: <FileText className="size-4 text-ink-3" aria-hidden />, onClick: () => window.open(`/orders/${i.order_id}/report-preview`, '_blank', 'noopener'), hidden: !can('reports.print') },
                    { key: 'order', label: t('lab.openOrder'), icon: <ClipboardList className="size-4 text-ink-3" aria-hidden />, href: `/orders/${i.order_id}`, hidden: !can('orders.view') },
                ]}
                searchKey="patient_name" searchPlaceholder={t('lab.f.patientPh')} filters={filters} columns={columns} error={list.error?.message} emptyTitle={t('lab.queue.empty')}
            />
        </AppLayout>
    );
}
