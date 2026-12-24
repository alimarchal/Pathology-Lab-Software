import { useCallback, useEffect, useState } from 'react';
import { FileCheck2, FileText } from 'lucide-react';
import { Button, LinkButton, useToast } from '@/components/ui';
import { useConfirm } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

interface Group { key: string; label: string; has_approved: boolean; pending: boolean; stale: boolean; report_id: string | null }

/**
 * "Issue report": turns approved results into the final PDF(s) of the visit. Shows only to people who may sign reports, and only while a report of the
 * visit is fully approved and not issued yet (or its results were corrected since, which needs a reason). `showOpen` offers the finished report instead.
 */
export function IssueReport({ orderId, version, showOpen = false, onIssued }: { orderId: string; version?: string; showOpen?: boolean; onIssued?: () => void }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const confirm = useConfirm();
    const [groups, setGroups] = useState<Group[]>([]);
    const [busy, setBusy] = useState(false);
    const allowed = can('reports.sign') && can('reports.view');

    const load = useCallback(() => api.get<{ data: Group[] }>(`/orders/${orderId}/report-groups`).then((r) => setGroups(r.data)).catch(() => setGroups([])), [orderId]);
    useEffect(() => { if (allowed) void load(); }, [allowed, load, version]);

    if (!allowed) return null;
    const ready = groups.filter((g) => g.has_approved && !g.pending && g.stale);
    const corrected = ready.some((g) => g.report_id !== null);
    const issued = groups.find((g) => g.report_id !== null);

    if (ready.length === 0) {
        return showOpen && issued ? <span data-testid="open-report"><LinkButton size="sm" href={groups.length === 1 ? `/reports/view/${issued.report_id}` : `/orders/${orderId}`} icon={<FileText className="size-4" aria-hidden />}>{t('lab.issue.open')}</LinkButton></span> : null;
    }

    const issue = async () => {
        let reason: string | undefined;
        if (corrected) {
            const r = await confirm({ title: t('lab.issue.again'), description: t('lab.issue.againDesc'), confirmLabel: t('lab.issue.do'), reason: { required: true, minLength: 5 } });
            if (!r.confirmed) return;
            reason = r.reason;
        }
        setBusy(true);
        try {
            const r = await api.post<{ reports: unknown[] }>(`/orders/${orderId}/reports`, { groups: ready.map((g) => g.key), only_changed: true, ...(reason ? { amendment_reason: reason } : {}) });
            toast.success(t('lab.issue.done', { n: r.reports.length }));
            await load();
            onIssued?.();
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    return <Button size="sm" variant="primary" icon={<FileCheck2 className="size-4" aria-hidden />} loading={busy} onClick={() => void issue()} data-testid="issue-report">{t('lab.issue.do')}</Button>;
}
