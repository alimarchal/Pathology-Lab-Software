import { useState, type ReactNode } from 'react';
import { Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { useLabError } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { api } from '@/lib/http';
import type { RejectionReason, SampleRow } from '@/lib/lab/types';

/** Collect / receive / reject one tube (shared by the collection desk and the receive screen). `done` runs after every successful action. */
export function useSampleActions(reasons: RejectionReason[], done: () => void, numberingMode: string = 'auto'): {
    collect: (s: Pick<SampleRow, 'id' | 'barcode'>) => Promise<boolean>;
    /** Collect while typing / scanning the tube barcode (modes manual and auto_or_scan). */
    collectScanned: (s: Pick<SampleRow, 'id' | 'barcode'>) => void;
    /** Change the number of an existing tube (needs samples.edit_barcode); reprints the label. */
    editBarcode: (s: Pick<SampleRow, 'id' | 'barcode'>) => void;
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

    const [bc, setBc] = useState<{ sample: Pick<SampleRow, 'id' | 'barcode'>; kind: 'collect' | 'edit' } | null>(null);
    const [bcValue, setBcValue] = useState('');
    const [bcError, setBcError] = useState<string | null>(null);
    const [bcBusy, setBcBusy] = useState(false);

    const submitBarcode = async () => {
        if (!bc) return;
        const code = bcValue.trim();
        if (!code) {
            setBcError(t('lab.collect.needBarcode'));
            return;
        }
        setBcBusy(true);
        try {
            if (bc.kind === 'collect') {
                await api.post(`/lab/samples/${bc.sample.id}/collect`, { barcode: code });
                toast.success(t('lab.sample.collected', { code: code.toUpperCase() }));
            } else {
                const r = await api.post<{ data: { barcode: string; label_url: string } }>(`/lab/samples/${bc.sample.id}/barcode`, { barcode: code });
                toast.success(t('lab.sample.barcodeChanged', { code: r.data.barcode }));
                window.open(r.data.label_url, '_blank', 'noopener');
            }
            setBc(null);
            done();
        } catch (e) {
            setBcError(err(e));
        } finally {
            setBcBusy(false);
        }
    };

    const act = async (verb: 'collect' | 'receive', s: Pick<SampleRow, 'id' | 'barcode'>): Promise<boolean> => {
        // manual numbering: a tube without a number yet needs its barcode first
        if (verb === 'collect' && numberingMode === 'manual' && s.barcode.startsWith('TMP-')) {
            setBcValue('');
            setBcError(null);
            setBc({ sample: s, kind: 'collect' });
            return false;
        }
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

    const barcodeDialog = (
        <Sheet
            open={bc !== null} onClose={() => setBc(null)} placement="center" title={bc?.kind === 'edit' ? t('lab.sample.editBarcodeTitle') : t('lab.collect.barcode')}
            footer={<><Button onClick={() => setBc(null)}>{t('common.cancel')}</Button><Button variant="primary" loading={bcBusy} onClick={() => void submitBarcode()} data-testid="barcode-confirm">{bc?.kind === 'edit' ? t('lab.sample.save') : t('lab.collect.withBarcode')}</Button></>}
        >
            <form onSubmit={(e) => { e.preventDefault(); void submitBarcode(); }} className="flex flex-col gap-3">
                <p className="text-[13px] text-ink-3">{bc?.kind === 'edit' ? t('lab.sample.editBarcodeHint') : t(numberingMode === 'manual' ? 'lab.collect.barcodeHint.manual' : 'lab.collect.barcodeHint.auto_or_scan')}</p>
                <Input
                    label={t('lab.collect.barcode')} value={bcValue} data-autofocus data-testid="barcode-input" autoComplete="off" spellCheck={false} dir="ltr" className="font-mono tracking-wide"
                    onChange={(e) => { setBcValue(e.target.value.toUpperCase()); setBcError(null); }} error={bcError ?? undefined}
                />
                <button type="submit" className="hidden" aria-hidden tabIndex={-1} />
            </form>
        </Sheet>
    );
    const rejectDialog = (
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

    const dialog = <>{barcodeDialog}{rejectDialog}</>;

    return {
        collect: (s) => act('collect', s), receive: (s) => act('receive', s), reject: (s) => { setError(null); setTarget(s); }, dialog,
        collectScanned: (s) => { setBcValue(''); setBcError(null); setBc({ sample: s, kind: 'collect' }); },
        editBarcode: (s) => { setBcValue(s.barcode.startsWith('TMP-') ? '' : s.barcode); setBcError(null); setBc({ sample: s, kind: 'edit' }); },
    };
}
