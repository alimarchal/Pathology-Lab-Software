import { useCallback, useEffect, useState } from 'react';
import { Banknote, Lock, Unlock } from 'lucide-react';
import { Button, Sheet, Textarea, useToast } from '@/components/ui';
import { FormAlert, MoneyInput, useApiForm } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { methodLabel, reasonText, useMoney } from '@/lib/counter';
import { usePermission } from '@/lib/permissions';
import type { ShiftSummary } from '@/types/counter';

/** The signed-in cashier's open shift (null = none). Re-fetched after open/close. */
export function useCurrentShift(): { shift: ShiftSummary | null; loading: boolean; reload: () => void; set: (s: ShiftSummary | null) => void } {
    const { can } = usePermission();
    const allowed = can('shifts.open') || can('shifts.close');
    const [shift, setShift] = useState<ShiftSummary | null>(null);
    const [loading, setLoading] = useState(allowed);
    const [tick, setTick] = useState(0);
    useEffect(() => {
        if (!allowed) return;
        const ac = new AbortController();
        setLoading(true);
        api.get<{ data: ShiftSummary | null }>('/lab/shifts/current', undefined, ac.signal)
            .then((r) => setShift(r.data))
            .catch(() => undefined)
            .finally(() => setLoading(false));
        return () => ac.abort();
    }, [allowed, tick]);
    const reload = useCallback(() => setTick((n) => n + 1), []);
    return { shift, loading, reload, set: setShift };
}

export function OpenShiftSheet({ open, onClose, onOpened }: { open: boolean; onClose: () => void; onOpened: (s: ShiftSummary) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({ opening_cash: '0.00' });
    const save = async () => {
        try {
            const res = await form.submit<{ message: string; data: ShiftSummary }>('POST', '/lab/shifts/open');
            toast.success(t('cn.shift.opened'));
            onOpened(res.data);
            onClose();
        } catch {
            /* surfaced via form errors */
        }
    };
    return (
        <Sheet
            open={open}
            onClose={onClose}
            placement="center"
            title={t('cn.shift.openTitle')}
            description={t('cn.shift.openDesc')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" loading={form.processing} icon={<Unlock className="size-4" aria-hidden />} onClick={() => void save()}>
                        {t('cn.shift.open')}
                    </Button>
                </>
            }
        >
            <form onSubmit={(e) => { e.preventDefault(); void save(); }} className="flex flex-col gap-4">
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                <MoneyInput label={t('cn.shift.openingCash')} hint={t('cn.shift.openingHint')} value={form.data.opening_cash} onChange={(v) => form.set('opening_cash', v)} error={form.errors.opening_cash} data-autofocus />
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
            </form>
        </Sheet>
    );
}

/** Cash reconciliation: expected (opening + cash in - cash refunds) vs counted. The variance is shown before and after closing. */
export function CloseShiftSheet({ shift, open, onClose, onClosed }: { shift: ShiftSummary; open: boolean; onClose: () => void; onClosed: (s: ShiftSummary) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const form = useApiForm({ counted_cash: shift.expected_cash, notes: '' });
    useEffect(() => {
        if (open) form.setData({ counted_cash: shift.expected_cash, notes: '' });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, shift.shift_id]);
    const variance = form.data.counted_cash === '' ? null : Number(form.data.counted_cash) - Number(shift.expected_cash);
    const save = async () => {
        try {
            const res = await form.submit<{ message: string; data: ShiftSummary }>('POST', `/lab/shifts/${shift.shift_id}/close`);
            toast.success(t('cn.shift.closed'));
            onClosed(res.data);
            onClose();
        } catch (e) {
            if (!(e instanceof HttpError)) throw e;
        }
    };
    const methods = Object.entries(shift.payments_by_method);
    return (
        <Sheet
            open={open}
            onClose={onClose}
            placement="center"
            title={t('cn.shift.closeTitle')}
            description={t('cn.shift.closeDesc')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" loading={form.processing} icon={<Lock className="size-4" aria-hidden />} onClick={() => void save()}>
                        {t('cn.shift.close')}
                    </Button>
                </>
            }
        >
            <form onSubmit={(e) => { e.preventDefault(); void save(); }} className="flex flex-col gap-4">
                <FormAlert message={form.formError} />
                <dl className="grid grid-cols-2 gap-3 rounded-xl bg-surface-2 p-4 text-[14px]">
                    <dt className="text-ink-3">{t('cn.shift.openingCash')}</dt>
                    <dd className="text-end tabular-nums">{money(shift.opening_cash)}</dd>
                    {methods.map(([m, v]) => (
                        <div key={m} className="contents">
                            <dt className="text-ink-3">{t('cn.shift.collected', { method: methodLabel(m) })}</dt>
                            <dd className="text-end tabular-nums">{money(v)}</dd>
                        </div>
                    ))}
                    {Object.entries(shift.refunds_by_method).map(([m, v]) => (
                        <div key={`r${m}`} className="contents">
                            <dt className="text-ink-3">{t('cn.shift.refunded', { method: methodLabel(m) })}</dt>
                            <dd className="text-end tabular-nums text-danger">-{money(v)}</dd>
                        </div>
                    ))}
                    <dt className="font-semibold text-ink">{t('cn.shift.expectedCash')}</dt>
                    <dd className="text-end font-semibold tabular-nums" data-testid="expected-cash">{money(shift.expected_cash)}</dd>
                </dl>
                <MoneyInput label={t('cn.shift.countedCash')} value={form.data.counted_cash} onChange={(v) => form.set('counted_cash', v)} error={form.errors.counted_cash} data-autofocus />
                {variance !== null ? (
                    <p className={`flex items-center gap-2 rounded-lg px-3 py-2 text-[14px] ${Math.abs(variance) < 0.005 ? 'bg-success-soft text-success' : 'bg-warning-soft text-warning'}`} data-testid="variance">
                        <Banknote className="size-4" aria-hidden />
                        {Math.abs(variance) < 0.005 ? t('cn.shift.balanced') : t('cn.shift.variance', { amount: money(variance.toFixed(2)) })}
                    </p>
                ) : null}
                <Textarea label={t('cn.shift.notes')} value={form.data.notes} onChange={(e) => form.set('notes', e.target.value)} error={form.errors.notes} rows={2} />
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
            </form>
        </Sheet>
    );
}
