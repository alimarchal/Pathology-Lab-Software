import { useEffect, useState } from 'react';
import { AlertTriangle } from 'lucide-react';
import { Button, Checkbox, Input, Select, Sheet, useToast } from '@/components/ui';
import { DateField } from '@/components/form/inputs';
import { useApiForm } from '@/components/form/useApiForm';
import { HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { RELATIONS, type PatientCard } from '@/types/household';

interface Candidate {
    id: string;
    mrn: string;
    name: string;
    dob: string;
    blocking: boolean;
}

interface Props {
    /** The patient whose household the new person joins (phone, address and city are reused from there). */
    anchor: Pick<PatientCard, 'id' | 'name' | 'phone_hint'> | null;
    onClose: () => void;
    /** Receives the newly registered member (or the existing patient the user chose instead). */
    onCreated: (member: { id: string; name: string }) => void;
}

/** "Add family member": name, sex, age and relation only. The phone and address come from the household, nothing is retyped. */
export function FamilyMemberSheet({ anchor, onClose, onCreated }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({ name: '', sex: 'male', age_years: '', dob: '', household_relation: 'child', is_guardian: false });
    const [dups, setDups] = useState<Candidate[]>([]);

    useEffect(() => {
        if (anchor) {
            form.setData({ name: '', sex: 'male', age_years: '', dob: '', household_relation: 'child', is_guardian: false });
            setDups([]);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [anchor?.id]);

    if (!anchor) return null;

    const save = async (confirm: boolean) => {
        const d = form.data;
        try {
            const res = await form.submit<{ message: string; data: { id: string; name: string } }>('POST', `/lab/patients/${anchor.id}/family`, {
                dob: d.dob || null, age_years: d.age_years === '' ? null : Number(d.age_years), confirm_duplicate: confirm,
            });
            toast.success(t('hh.fam.saved'));
            onCreated(res.data);
            onClose();
        } catch (e) {
            if (e instanceof HttpError && e.reason === 'duplicate_patient') {
                const list = e.context?.candidates;
                setDups(Array.isArray(list) ? (list as Candidate[]).filter((c) => c.blocking) : []);
            }
        }
    };

    return (
        <Sheet
            open
            onClose={onClose}
            title={t('hh.fam.title')}
            description={anchor.phone_hint ? t('hh.fam.desc', { phone: anchor.phone_hint }) : t('hh.fam.descNoPhone')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" loading={form.processing} onClick={() => void save(dups.length > 0)} data-testid="family-save">
                        {dups.length > 0 ? t('hh.fam.createAnyway') : t('hh.fam.save')}
                    </Button>
                </>
            }
        >
            <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(dups.length > 0); }} data-testid="family-form">
                {form.formError && dups.length === 0 ? <p role="alert" className="rounded-lg bg-danger-soft px-3 py-2 text-[13px] text-danger">{form.formError}</p> : null}
                {dups.length > 0 ? (
                    <div role="alert" className="rounded-xl bg-warning-soft p-3">
                        <p className="flex items-center gap-2 text-[13px] font-semibold text-warning"><AlertTriangle className="size-4" aria-hidden />{t('hh.fam.dup')}</p>
                        <ul className="mt-2 flex flex-col gap-1.5">
                            {dups.map((c) => (
                                <li key={c.id} className="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2 text-[13px]">
                                    <span className="min-w-0 truncate"><span className="font-medium text-ink">{c.name}</span> <span className="ltr-iso text-ink-3">{c.mrn}</span></span>
                                    <Button size="sm" onClick={() => { onCreated({ id: c.id, name: c.name }); onClose(); }}>{t('hh.fam.useExisting')}</Button>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
                <Input label={t('patient.name')} value={form.data.name} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required autoComplete="off" data-autofocus />
                <div className="grid grid-cols-2 gap-3">
                    <Select label={t('patient.sex')} value={form.data.sex} onChange={(e) => form.set('sex', e.target.value)} error={form.errors.sex} options={[{ value: 'male', label: t('patient.male') }, { value: 'female', label: t('patient.female') }, { value: 'other', label: t('patient.other') }]} />
                    <Input label={t('patient.ageYears')} inputMode="numeric" value={form.data.age_years} onChange={(e) => form.set('age_years', e.target.value.replace(/\D/g, ''))} error={form.errors.age_years} />
                </div>
                <DateField label={t('patient.dob')} value={form.data.dob} onChange={(v) => form.set('dob', v)} error={form.errors.dob} max={new Date().toISOString().slice(0, 10)} hint={t('patient.dobHint')} />
                <Select label={t('hh.fam.relation', { name: anchor.name })} value={form.data.household_relation} onChange={(e) => form.set('household_relation', e.target.value)} error={form.errors.household_relation} options={RELATIONS.map((r) => ({ value: r, label: t(`hh.rel.${r}` as MessageKey) }))} />
                <Checkbox label={t('hh.fam.guardian')} checked={form.data.is_guardian} onChange={(e) => form.set('is_guardian', e.target.checked)} />
                <button type="submit" className="hidden" aria-hidden tabIndex={-1} />
            </form>
        </Sheet>
    );
}
