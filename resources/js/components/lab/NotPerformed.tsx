import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Ban, Undo2 } from 'lucide-react';
import { Button, Popover, useToast } from '@/components/ui';
import { Input } from '@/components/ui';
import { useLabError } from '@/components/lab/badges';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import type { SheetRow } from '@/lib/lab/types';

const url = (orderId: string, itemId: string, parameterId: string): string => `/lab/orders/${orderId}/results/items/${itemId}/parameters/${parameterId}/not-performed`;

/** Switch one parameter off for THIS patient and order line, with a reason. No test has to be re-selected; "Undo" brings it back. */
export function NotPerformedButton({ orderId, itemId, row }: { orderId: string; itemId: string; row: SheetRow }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const presets = [t('ux.np.r1'), t('ux.np.r2'), t('ux.np.r3')];

    const apply = async (close: () => void) => {
        if (reason.trim() === '') return;
        setBusy(true);
        try {
            await api.put(url(orderId, itemId, row.parameter_id), { not_performed: true, reason: reason.trim() });
            toast.success(t('ux.np.done'));
            close();
            setReason('');
            router.reload({ only: ['sheet'] });
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Popover
            label={t('ux.np.title')}
            align="start"
            trigger={(p) => (
                <button {...p} className="no-print inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[12px] text-ink-2 opacity-0 transition hover:bg-hover hover:text-ink focus-visible:opacity-100 group-focus-within:opacity-100 group-hover:opacity-100 [@media(hover:none)]:opacity-100" aria-label={`${t('ux.np.action')}: ${row.name}`} data-testid={`np-open-${row.code ?? row.parameter_id}`}>
                    <Ban className="size-3" aria-hidden />{t('ux.np.action')}
                </button>
            )}
            panelClassName="w-72 p-3"
        >
            {({ close }) => (
                <form onSubmit={(e) => { e.preventDefault(); void apply(close); }} className="flex flex-col gap-3">
                    <div>
                        <p className="text-[14px] font-semibold text-ink">{row.name}</p>
                        <p className="text-[12px] text-ink-3">{t('ux.np.hint')}</p>
                    </div>
                    <Input label={t('ux.np.reason')} value={reason} maxLength={200} onChange={(e) => setReason(e.target.value)} autoFocus data-testid="np-reason" />
                    <div className="flex flex-wrap gap-1.5">
                        {presets.map((r) => (
                            <button key={r} type="button" onClick={() => setReason(r)} className="rounded-full bg-active px-2.5 py-1 text-[12px] text-ink-2 hover:bg-[var(--border-strong)]">{r}</button>
                        ))}
                    </div>
                    <Button type="submit" variant="primary" size="sm" loading={busy} disabled={reason.trim() === ''} data-testid="np-apply">{t('ux.np.apply')}</Button>
                </form>
            )}
        </Popover>
    );
}

/** Under the grid: what was switched off for this line, why, and a one-click undo. */
export function NotPerformedStrip({ orderId, itemId, rows, canEdit }: { orderId: string; itemId: string; rows: SheetRow[]; canEdit: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [busy, setBusy] = useState<string | null>(null);
    if (rows.length === 0) return null;

    const undo = async (row: SheetRow) => {
        setBusy(row.parameter_id);
        try {
            await api.put(url(orderId, itemId, row.parameter_id), { not_performed: false });
            toast.success(t('ux.np.restored'));
            router.reload({ only: ['sheet'] });
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(null);
        }
    };

    return (
        <div className="border-t border-line bg-surface-2 px-4 py-2.5 text-[13px]" data-testid="np-strip">
            <p className="font-medium text-ink-2">{t('ux.np.summary', { n: rows.length })}</p>
            <ul className="mt-1.5 flex flex-col gap-1">
                {rows.map((r) => (
                    <li key={r.parameter_id} className="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span className="font-medium text-ink">{r.name}</span>
                        <span className="text-ink-2">{r.not_performed?.reason}</span>
                        {canEdit ? (
                            <Button size="sm" variant="ghost" icon={<Undo2 className="size-3.5" aria-hidden />} loading={busy === r.parameter_id} onClick={() => void undo(r)} data-testid={`np-undo-${r.code ?? r.parameter_id}`}>{t('ux.np.undo')}</Button>
                        ) : null}
                    </li>
                ))}
            </ul>
        </div>
    );
}
