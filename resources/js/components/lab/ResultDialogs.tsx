import { useState } from 'react';
import { Button, Input, Sheet, Textarea, Select } from '@/components/ui';
import { useApiForm } from '@/components/form';
import { useToast } from '@/components/ui';
import { useLabError } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { api, HttpError } from '@/lib/http';

export interface CriticalTarget {
    resultId: string;
    name: string;
    /** narrative reports log the call on the order line instead of a result row */
    narrativeItem?: string;
}

/** Documented phone call for a critical value: who was called, role, read-back confirmed. Required before approval. */
export function CriticalCallDialog({ target, onClose, onLogged }: { target: CriticalTarget | null; onClose: () => void; onLogged: (resultId: string) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const form = useApiForm({ called_to: '', role: 'physician', read_back: false, contact: '', notes: '' });
    const submit = async () => {
        if (!target) return;
        try {
            const url = target.narrativeItem ? `/lab/narrative/${target.narrativeItem}/critical-call` : `/lab/results/${target.resultId}/critical-call`;
            await form.submit('POST', url);
            toast.success(t('lab.critical.logged'));
            onLogged(target.resultId);
            form.setData({ called_to: '', role: 'physician', read_back: false, contact: '', notes: '' });
            onClose();
        } catch (e) {
            if (!(e instanceof HttpError)) toast.error(err(e));
        }
    };
    return (
        <Sheet
            open={target !== null} onClose={onClose} placement="center" title={t('lab.critical.title')} description={target ? t('lab.critical.desc', { name: target.name }) : undefined}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="danger" loading={form.processing} onClick={() => void submit()} data-testid="critical-save">{t('lab.critical.save')}</Button></>}
        >
            <div className="flex flex-col gap-3">
                {form.formError ? <p role="alert" className="text-sm text-danger">{form.formError}</p> : null}
                <Input label={t('lab.critical.calledTo')} value={form.data.called_to} onChange={(e) => form.set('called_to', e.target.value)} error={form.errors.called_to} required data-autofocus />
                <Select label={t('lab.critical.role')} value={form.data.role} onChange={(e) => form.set('role', e.target.value)} options={['physician', 'nurse', 'patient', 'relative', 'other'].map((r) => ({ value: r, label: t(`lab.role.${r}` as 'lab.role.other') }))} />
                <Input label={t('lab.critical.contact')} value={form.data.contact} onChange={(e) => form.set('contact', e.target.value)} error={form.errors.contact} />
                <label className="inline-flex items-center gap-2.5 text-sm text-ink">
                    <input type="checkbox" checked={form.data.read_back} onChange={(e) => form.set('read_back', e.target.checked)} className="size-[18px] accent-[var(--accent)]" data-testid="critical-readback" />
                    {t('lab.critical.readBack')}
                </label>
                {form.errors.read_back ? <p role="alert" className="text-xs text-danger">{t('lab.err.read_back_required')}</p> : null}
                <Textarea label={t('lab.critical.notes')} value={form.data.notes} onChange={(e) => form.set('notes', e.target.value)} rows={2} />
            </div>
        </Sheet>
    );
}

export interface AmendTarget {
    resultId: string;
    name: string;
    value: string;
    critical: boolean;
}

/** Amendment of a verified / released value: new value + reason (>= 5 chars). Released results go to an amendment awaiting approval. */
export function AmendDialog({ target, onClose, onDone }: { target: AmendTarget | null; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [value, setValue] = useState('');
    const [reason, setReason] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [seen, setSeen] = useState<string | null>(null);
    if (target && seen !== target.resultId) {
        setSeen(target.resultId);
        setValue(target.value);
        setReason('');
        setErrors({});
    }
    const submit = async () => {
        if (!target) return;
        setBusy(true);
        try {
            await api.post(`/lab/results/${target.resultId}/amend`, { value, reason });
            toast.success(t('lab.amend.done'));
            onDone();
            onClose();
        } catch (e) {
            const x = e as { errors?: Record<string, string[]>; message?: string };
            setErrors(Object.fromEntries(Object.entries(x.errors ?? {}).map(([k, v]) => [k, v[0] ?? ''])));
            if (!x.errors || Object.keys(x.errors).length === 0) toast.error(x.message ?? t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Sheet
            open={target !== null} onClose={onClose} placement="center" title={t('lab.amend.title')} description={target?.name}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void submit()} data-testid="amend-save">{t('lab.amend.save')}</Button></>}
        >
            <div className="flex flex-col gap-3">
                <Input label={t('lab.amend.newValue')} value={value} onChange={(e) => setValue(e.target.value)} error={errors.value} data-autofocus />
                <Textarea label={t('lab.amend.reason')} value={reason} onChange={(e) => setReason(e.target.value)} error={errors.reason} hint={t('lab.amend.reasonHint')} rows={3} />
            </div>
        </Sheet>
    );
}
