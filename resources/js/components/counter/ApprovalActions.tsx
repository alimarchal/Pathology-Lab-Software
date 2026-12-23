import { useState } from 'react';
import { usePage } from '@inertiajs/react';
import { Check, X } from 'lucide-react';
import { Button, useToast } from '@/components/ui';
import { useConfirm } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { reasonText } from '@/lib/counter';
import { usePermission } from '@/lib/permissions';
import type { SharedProps } from '@/types/shared';
import type { ApprovalRow } from '@/types/counter';

const PERM = { discount: 'discounts.approve', waiver: 'waivers.approve', refund: 'payments.refund' } as const;

/** Approve / reject (a DIFFERENT person than the requester) or withdraw (the requester). The server enforces the same rules. */
export function ApprovalActions({ approval, onDone }: { approval: ApprovalRow; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const me = usePage<SharedProps>().props.auth?.user.id;
    const [busy, setBusy] = useState(false);
    if (approval.status !== 'pending') return null;
    const mine = approval.requested_by === me;

    const run = async (fn: () => Promise<unknown>, ok: string) => {
        setBusy(true);
        try {
            await fn();
            toast.success(ok);
            onDone();
        } catch (e) {
            toast.error(e instanceof HttpError ? reasonText(e.reason, e.message) : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    if (mine) {
        return <Button size="sm" loading={busy} onClick={() => void run(() => api.post(`/lab/approvals/${approval.id}/cancel`), t('cn.appr.withdrawn'))}>{t('cn.appr.withdraw')}</Button>;
    }
    if (!can(PERM[approval.kind])) return <span className="text-xs text-ink-3">{t('cn.appr.noRight')}</span>;
    return (
        <span className="inline-flex gap-1.5">
            <Button size="sm" loading={busy} icon={<Check className="size-4" aria-hidden />} data-testid="approve" onClick={() => void run(() => api.post(`/lab/approvals/${approval.id}/approve`, {}), t('cn.appr.approved'))}>{t('cn.appr.approve')}</Button>
            <Button
                size="sm"
                variant="ghost"
                disabled={busy}
                icon={<X className="size-4" aria-hidden />}
                onClick={async () => {
                    const r = await confirm({ title: t('cn.appr.rejectTitle'), danger: true, confirmLabel: t('cn.appr.reject'), reason: { required: true, minLength: 3 } });
                    if (r.confirmed) await run(() => api.post(`/lab/approvals/${approval.id}/reject`, { reason: r.reason }), t('cn.appr.rejected'));
                }}
            >
                {t('cn.appr.reject')}
            </Button>
        </span>
    );
}
