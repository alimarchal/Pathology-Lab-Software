import { useState, type ReactNode } from 'react';
import { Button, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { useLabError } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { api } from '@/lib/http';
import type { RejectionReason, SampleRow } from '@/lib/lab/types';

/** Collect / receive / reject one tube (shared by the collection desk and the receive screen). `done` runs after every successful action. */
export function useSampleActions(reasons: RejectionReason[], done: () => void): {
    collect: (s: Pick<SampleRow, 'id' | 'barcode'>) => Promise<boolean>;
    receive: (s: Pick<SampleRow, 'id' | 'barcode'>) => Promise<boolean>;
    reject: (s: Pick<SampleRow, 'id' | 'barcode'>) => void;
    dialog: ReactNode;
} {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [target, setTarget] = useState<Pick<SampleRow, 'id' | 'barcode'> | null>(null);
    const [reasonId, setReasonId] = useState('');
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const act = async (verb: 'collect' | 'receive', s: Pick<SampleRow, 'id' | 'barcode'>): Promise<boolean> => {
        try {
            await api.post(`/lab/samples/${s.id}/${verb}`);
            toast.success(t(verb === 'collect' ? 'lab.sample.collected' : 'lab.sample.received', { code: s.barcode }));
            done();
            return true;
        } catch (e) {
            toast.error(err(e));
            return false;
        }
    };

    const submitReject = async () => {
        if (!target) return;
        if (!reasonId) {
            setError(t('lab.sample.reasonRequired'));
            return;
        }
        setBusy(true);
        try {
            const res = await api.post<{ data: { replacement: { barcode: string } | null } }>(`/lab/samples/${target.id}/reject`, { rejection_reason_id: reasonId, note: note || null });
            toast.success(res.data.replacement ? t('lab.sample.rejectedRecollect', { code: res.data.replacement.barcode }) : t('lab.sample.rejected', { code: target.barcode }));
            setTarget(null);
            setReasonId('');
            setNote('');
            done();
        } catch (e) {
            setError(err(e));
        } finally {
            setBusy(false);
        }
    };

    const dialog = (
        <Sheet
            open={target !== null} onClose={() => setTarget(null)} placement="center" title={t('lab.sample.rejectTitle', { code: target?.barcode ?? '' })}
            footer={<><Button onClick={() => setTarget(null)}>{t('common.cancel')}</Button><Button variant="danger" loading={busy} onClick={() => void submitReject()} data-testid="reject-confirm">{t('lab.sample.reject')}</Button></>}
        >
            <div className="flex flex-col gap-3">
                <Select
                    label={t('lab.sample.reason')} value={reasonId} data-autofocus onChange={(e) => { setReasonId(e.target.value); setError(null); }} error={error ?? undefined}
                    options={[{ value: '', label: t('lab.sample.pickReason') }, ...reasons.map((r) => ({ value: r.id, label: r.requires_recollection ? `${r.name} (${t('lab.sample.recollect')})` : r.name }))]}
                />
                <Textarea label={t('lab.sample.note')} value={note} onChange={(e) => setNote(e.target.value)} rows={2} />
            </div>
        </Sheet>
    );

    return { collect: (s) => act('collect', s), receive: (s) => act('receive', s), reject: (s) => { setError(null); setTarget(s); }, dialog };
}
