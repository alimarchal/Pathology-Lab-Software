import { useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { DateField, PhoneInput } from '@/components/form/inputs';
import { useApiForm } from '@/components/form/useApiForm';
import { HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import type { AsyncOption } from '@/components/form/AsyncSelect';

export interface CreatedPatient {
    id: string;
    mrn: string;
    name: string;
    sex: string | null;
    dob: string | null;
}

interface Candidate {
    id: string;
    mrn: string;
    name: string;
    phone?: string | null;
    dob?: string | null;
    blocking?: boolean;
}

interface Props {
    open: boolean;
    onClose: () => void;
    /** Receives the new (or chosen existing) patient; pass `toOption(p)` to an <AsyncSelect>. */
    onCreated: (patient: CreatedPatient) => void;
    initialName?: string;
}

export const toOption = (p: CreatedPatient): AsyncOption => ({ value: p.id, label: p.name, description: [p.mrn, p.sex, p.dob].filter(Boolean).join(' · ') });

/**
 * Register a patient without leaving the order screen. POST /lab/patients (permission patients.create).
 * Duplicate phone/CNIC -> backend `duplicate_patient` with `context.candidates`: the user picks an existing patient or confirms "create anyway".
 */
export function PatientQuickCreateSheet({ open, onClose, onCreated, initialName = '' }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({ name: initialName, sex: 'male', dob: '', age_years: '', phone: '', cnic: '', city: '' });
    const [candidates, setCandidates] = useState<Candidate[]>([]);

    const save = async (confirmDuplicate: boolean) => {
        const body = { ...form.data, dob: form.data.dob || null, age_years: form.data.age_years === '' ? null : Number(form.data.age_years), phone: form.data.phone || null, cnic: form.data.cnic || null, city: form.data.city || null };
        try {
            const res = await form.submit<{ message: string; data: CreatedPatient }>('POST', '/lab/patients', { ...body, confirm_duplicate: confirmDuplicate });
            toast.success(res.message);
            setCandidates([]);
            onCreated(res.data);
            onClose();
        } catch (e) {
            if (e instanceof HttpError && e.reason === 'duplicate_patient') {
                const list = e.context?.candidates;
                setCandidates(Array.isArray(list) ? (list as Candidate[]).filter((c) => c.blocking !== false) : []); // family members on the same phone are not duplicates
            }
        }
    };

    return (
        <Sheet
            open={open}
            onClose={onClose}
            title={t('patient.quick.title')}
            description={t('patient.quick.desc')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" loading={form.processing} onClick={() => void save(candidates.length > 0)}>
                        {candidates.length > 0 ? t('patient.quick.createAnyway') : t('patient.quick.save')}
                    </Button>
                </>
            }
        >
            <form
                className="flex flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    void save(candidates.length > 0);
                }}
            >
                {form.formError && candidates.length === 0 ? (
                    <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-[13px] text-danger">{form.formError}</p>
                ) : null}
                {candidates.length > 0 ? (
                    <div role="alert" className="rounded-xl bg-warning-soft p-3">
                        <p className="flex items-center gap-2 text-[13px] font-semibold text-warning">
                            <AlertTriangle className="size-4" aria-hidden />
                            {t('patient.quick.duplicate')}
                        </p>
                        <ul className="mt-2 flex flex-col gap-1.5">
                            {candidates.map((c) => (
                                <li key={c.id} className="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2 text-[13px]">
                                    <span className="min-w-0 truncate">
                                        <span className="font-medium text-ink">{c.name}</span> <span className="text-ink-3">{c.mrn}</span>
                                    </span>
                                    <Button size="sm" onClick={() => { onCreated({ id: c.id, mrn: c.mrn, name: c.name, sex: null, dob: c.dob ?? null }); setCandidates([]); onClose(); }}>
                                        {t('patient.quick.useExisting')}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                <Input label={t('patient.name')} value={form.data.name} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required autoComplete="off" data-autofocus />
                <div className="grid grid-cols-2 gap-3">
                    <Select
                        label={t('patient.sex')}
                        value={form.data.sex}
                        onChange={(e) => form.set('sex', e.target.value)}
                        error={form.errors.sex}
                        options={[{ value: 'male', label: t('patient.male') }, { value: 'female', label: t('patient.female') }, { value: 'other', label: t('patient.other') }]}
                    />
                    <Input label={t('patient.ageYears')} inputMode="numeric" value={form.data.age_years} onChange={(e) => form.set('age_years', e.target.value.replace(/\D/g, ''))} error={form.errors.age_years} />
                </div>
                <DateField label={t('patient.dob')} value={form.data.dob} onChange={(v) => form.set('dob', v)} error={form.errors.dob} max={new Date().toISOString().slice(0, 10)} hint={t('patient.dobHint')} />
                <PhoneInput label={t('patient.phone')} value={form.data.phone} onChange={(v) => form.set('phone', v)} error={form.errors.phone} />
                <Input label="CNIC" inputMode="numeric" placeholder="35202-1234567-1" dir="ltr" value={form.data.cnic} onChange={(e) => form.set('cnic', e.target.value.replace(/[^\d-]/g, ''))} error={form.errors.cnic} />
                <Input label={t('patient.city')} value={form.data.city} onChange={(e) => form.set('city', e.target.value)} error={form.errors.city} />
                <button type="submit" className="hidden" aria-hidden tabIndex={-1} />
            </form>
        </Sheet>
    );
}
