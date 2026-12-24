import { useEffect, useRef, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, ChevronDown, UsersRound } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Checkbox, Input, Select, Skeleton, Textarea, useToast } from '@/components/ui';
import { DateField, Form, FormAlert, FormSection, PhoneInput, useApiForm } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { DuplicateCandidate, PatientDetail } from '@/types/counter';
import { RELATIONS } from '@/types/household';


const empty = {
    name: '', sex: 'male', dob: '', age_years: '', age_months: '', phone: '', cnic: '', email: '', address: '', city: '', guardian_name: '', blood_group: '', alert_note: '',
    is_vip: false, is_infectious_risk: false, is_pregnant: false, is_difficult_draw: false, referrer_report_access: 'inherit',
};

export default function PatientEdit({ patientId }: { patientId: string | null }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({ ...empty });
    const [loading, setLoading] = useState(Boolean(patientId));
    const [dups, setDups] = useState<DuplicateCandidate[]>([]);
    const [confirmed, setConfirmed] = useState(false);
    const [relation, setRelation] = useState('');
    const [more, setMore] = useState(false);
    const lastCheck = useRef('');

    useEffect(() => {
        if (!patientId) return;
        api.get<{ data?: PatientDetail } & Partial<PatientDetail>>(`/lab/patients/${patientId}`)
            .then((raw) => {
                const p = ((raw as { patient?: PatientDetail }).patient ?? raw.data ?? raw) as PatientDetail;
                form.setData({
                    ...empty, name: p.name, sex: p.sex ?? 'male', dob: p.dob ?? '', phone: p.phone ?? '', cnic: p.cnic ?? '', email: p.email ?? '', address: p.address ?? '', city: p.city ?? '',
                    guardian_name: p.guardian_name ?? '', blood_group: p.blood_group ?? '', alert_note: p.alert_note ?? '', is_vip: p.is_vip, is_infectious_risk: p.is_infectious_risk,
                    is_pregnant: p.is_pregnant, is_difficult_draw: p.is_difficult_draw,
                    referrer_report_access: (p as { referrer_report_access?: string }).referrer_report_access ?? 'inherit',
                });
                // anything already filled in the extra part is shown, never hidden behind the disclosure
                const access = (p as { referrer_report_access?: string }).referrer_report_access ?? 'inherit';
                setMore(Boolean(p.email || p.blood_group || p.alert_note || p.is_vip || p.is_infectious_risk || p.is_pregnant || p.is_difficult_draw || access !== 'inherit'));
            })
            .catch(() => toast.error(t('common.loadError')))
            .finally(() => setLoading(false));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [patientId]);

    /** Blind-index duplicate check on blur of phone / CNIC / name+dob (create only). */
    const check = async () => {
        if (patientId) return;
        const d = form.data;
        const key = `${d.phone}|${d.cnic}|${d.name}|${d.dob}`;
        if (key === lastCheck.current || (!d.phone && !d.cnic && !(d.name && d.dob))) return;
        lastCheck.current = key;
        try {
            const res = await api.post<{ data: DuplicateCandidate[] }>('/lab/patients/check-duplicates', { phone: d.phone || null, cnic: d.cnic || null, name: d.name || null, dob: d.dob || null, age_years: !d.dob && d.age_years !== '' ? Number(d.age_years) : null, sex: d.sex });
            setDups(res.data);
            // the warning is on screen: the button turns into the deliberate "Create anyway" so it is one click, not a failed save first
            setConfirmed(res.data.some((c) => c.blocking));
        } catch {
            /* the check is advisory */
        }
    };

    const save = async () => {
        const d = form.data;
        const body = {
            ...d, dob: d.dob || null, age_years: d.age_years === '' ? null : Number(d.age_years), age_months: d.age_months === '' ? null : Number(d.age_months),
            phone: d.phone || null, cnic: d.cnic || null, email: d.email || null, address: d.address || null, city: d.city || null, guardian_name: d.guardian_name || null,
            blood_group: d.blood_group || null, alert_note: d.alert_note || null,
        };
        try {
            const res = patientId
                ? await form.submit<{ message: string; data: { id: string } }>('PATCH', `/lab/patients/${patientId}`, body)
                : await form.submit<{ message: string; data: { id: string } }>('POST', '/lab/patients', { ...body, confirm_duplicate: confirmed, household_relation: relation || undefined });
            toast.success(res.message);
            router.visit(`/patients/${res.data.id}`);
        } catch (e) {
            if (e instanceof HttpError && e.reason === 'duplicate_patient') {
                setDups((e.context?.candidates as DuplicateCandidate[] | undefined) ?? []);
                setConfirmed(true);
            }
        }
    };

    const showMore = more || Boolean(form.errors.email || form.errors.alert_note);
    const strength = (s: DuplicateCandidate['strength']) => t(`hh.dup.${s}` as MessageKey);
    const likely = dups.filter((c) => c.blocking);
    const family = dups.filter((c) => !c.blocking);

    return (
        <AppLayout title={patientId ? t('cn.patient.edit') : t('cn.patient.register')}>
            {loading ? (
                <Skeleton className="h-96 w-full max-w-3xl" />
            ) : (
                <div className="max-w-3xl">
                    <Form onSubmit={() => void save()} processing={form.processing} onCancel={() => router.visit(patientId ? `/patients/${patientId}` : '/patients')} submitLabel={confirmed ? t('patient.quick.createAnyway') : t('common.save')}>
                        <FormAlert message={dups.length === 0 ? form.formError : null} />
                        {likely.length > 0 ? (
                            <div role="alert" className="rounded-2xl bg-warning-soft p-4" data-testid="duplicate-warning">
                                <p className="flex items-center gap-2 text-[14px] font-semibold text-warning">
                                    <AlertTriangle className="size-4" aria-hidden />
                                    {t('patient.quick.duplicate')}
                                </p>
                                <ul className="mt-2 flex flex-col gap-1.5">
                                    {likely.map((c) => (
                                        <li key={c.id} className="flex items-center justify-between gap-3 rounded-lg bg-surface px-3 py-2 text-[14px]">
                                            <span className="min-w-0 truncate">
                                                <span className="font-medium">{c.name}</span> <span className="ltr-iso text-ink-3">{c.mrn}</span> <span className="text-ink-3">· {strength(c.strength)}</span>
                                            </span>
                                            <Link href={`/patients/${c.id}`} className="text-accent underline">{t('patient.quick.useExisting')}</Link>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ) : null}
                        {family.length > 0 ? (
                            <div role="status" className="rounded-2xl bg-accent-soft p-4" data-testid="family-info">
                                <p className="flex items-center gap-2 text-[14px] font-semibold text-accent"><UsersRound className="size-4" aria-hidden />{t('hh.fam.sameNumber')}</p>
                                <ul className="mt-2 flex flex-col gap-1.5">
                                    {family.map((c) => (
                                        <li key={c.id} className="rounded-lg bg-surface px-3 py-2 text-[14px]">
                                            <span className="font-medium">{c.name}</span> <span className="ltr-iso text-ink-3">{c.mrn}</span> <span className="text-ink-3">· {strength(c.strength)}</span>
                                        </li>
                                    ))}
                                </ul>
                                {patientId ? null : (
                                    <div className="mt-3 max-w-xs">
                                        <Select label={t('hh.fam.relation', { name: family[0]!.name })} value={relation} onChange={(e) => setRelation(e.target.value)} options={[{ value: '', label: '-' }, ...RELATIONS.filter((r) => r !== 'self').map((r) => ({ value: r, label: t(`hh.rel.${r}` as MessageKey) }))]} />
                                    </div>
                                )}
                            </div>
                        ) : null}
                        <FormSection>
                            <Input label={t('patient.name')} required value={form.data.name} onChange={(e) => form.set('name', e.target.value)} onBlur={() => void check()} error={form.errors.name} autoComplete="off" data-autofocus />
                            <Select label={t('patient.sex')} value={form.data.sex} onChange={(e) => form.set('sex', e.target.value)} error={form.errors.sex} options={[{ value: 'male', label: t('patient.male') }, { value: 'female', label: t('patient.female') }, { value: 'other', label: t('patient.other') }]} />
                            <DateField label={t('patient.dob')} value={form.data.dob} onChange={(v) => { form.set('dob', v); }} onBlur={() => void check()} error={form.errors.dob} max={new Date().toISOString().slice(0, 10)} hint={t('patient.dobHint')} />
                            {patientId ? null : (
                                <div className="grid grid-cols-2 gap-3">
                                    <Input label={t('patient.ageYears')} inputMode="numeric" value={form.data.age_years} onChange={(e) => form.set('age_years', e.target.value.replace(/\D/g, ''))} error={form.errors.age_years} />
                                    <Input label={t('cn.patient.ageMonths')} inputMode="numeric" value={form.data.age_months} onChange={(e) => form.set('age_months', e.target.value.replace(/\D/g, ''))} error={form.errors.age_months} />
                                </div>
                            )}
                            <PhoneInput label={t('patient.phone')} value={form.data.phone} onChange={(v) => form.set('phone', v)} onBlur={() => void check()} error={form.errors.phone} />
                            <Input label="CNIC" inputMode="numeric" dir="ltr" placeholder="35202-1234567-1" value={form.data.cnic} onChange={(e) => form.set('cnic', e.target.value.replace(/[^\d-]/g, ''))} onBlur={() => void check()} error={form.errors.cnic} />
                            <Input label={t('cn.patient.guardian')} value={form.data.guardian_name} onChange={(e) => form.set('guardian_name', e.target.value)} error={form.errors.guardian_name} />
                            <Input label={t('patient.city')} value={form.data.city} onChange={(e) => form.set('city', e.target.value)} error={form.errors.city} />
                            <div className="sm:col-span-2">
                                <Textarea label={t('cn.patient.address')} value={form.data.address} onChange={(e) => form.set('address', e.target.value)} error={form.errors.address} rows={2} />
                            </div>
                        </FormSection>
                        <button type="button" aria-expanded={showMore} onClick={() => setMore(!showMore)} className="inline-flex items-center gap-1.5 self-start rounded text-[14px] font-medium text-accent">
                            <ChevronDown className={cn('size-4 transition', showMore && 'rotate-180')} aria-hidden />
                            {t('cn.patient.more')}
                        </button>
                        {showMore ? <FormSection>
                            <Input label={t('cn.patient.email')} type="email" dir="ltr" value={form.data.email} onChange={(e) => form.set('email', e.target.value)} error={form.errors.email} />
                            <Select label={t('cn.patient.bloodGroup')} value={form.data.blood_group} onChange={(e) => form.set('blood_group', e.target.value)} options={[{ value: '', label: '-' }, ...['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'].map((v) => ({ value: v, label: v }))]} />
                            <div className="flex flex-wrap gap-x-6 gap-y-3 sm:col-span-2">
                                <Checkbox label={t('cn.flag.vip')} checked={form.data.is_vip} onChange={(e) => form.set('is_vip', e.target.checked)} />
                                <Checkbox label={t('cn.flag.infectious')} checked={form.data.is_infectious_risk} onChange={(e) => form.set('is_infectious_risk', e.target.checked)} />
                                <Checkbox label={t('cn.flag.pregnant')} checked={form.data.is_pregnant} onChange={(e) => form.set('is_pregnant', e.target.checked)} />
                                <Checkbox label={t('cn.flag.difficult')} checked={form.data.is_difficult_draw} onChange={(e) => form.set('is_difficult_draw', e.target.checked)} />
                            </div>
                            <div className="sm:col-span-2">
                                <Select label={t('dp.patient.consent')} hint={t('dp.patient.consentHint')} value={form.data.referrer_report_access} onChange={(e) => form.set('referrer_report_access', e.target.value)}
                                    options={[{ value: 'inherit', label: t('dp.patient.consent.inherit') }, { value: 'allow', label: t('dp.patient.consent.allow') }, { value: 'deny', label: t('dp.patient.consent.deny') }]} />
                            </div>
                            <div className="sm:col-span-2">
                                <Input label={t('cn.patient.alertNote')} value={form.data.alert_note} onChange={(e) => form.set('alert_note', e.target.value)} error={form.errors.alert_note} />
                            </div>
                        </FormSection> : null}
                    </Form>
                </div>
            )}
        </AppLayout>
    );
}
