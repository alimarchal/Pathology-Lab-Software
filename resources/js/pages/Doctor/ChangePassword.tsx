import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { Button, Input } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { useI18n } from '@/lib/i18n';

interface Props {
    forced: boolean;
    rules: { min_length: number; mixed_case: boolean; numbers: boolean };
}

export default function DoctorChangePassword({ forced, rules }: Props) {
    const { t } = useI18n();
    const { data, setData, put, processing, errors } = useForm({ current_password: '', password: '', password_confirmation: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        put('/doctor/password');
    };
    return (
        <DoctorShell title={t('dp.password.title')} width="max-w-[440px]" active={forced ? undefined : 'profile'}>
            <div className="mb-6 text-center">
                <div className="mx-auto mb-3 grid size-12 place-items-center rounded-2xl bg-accent-soft text-accent"><ShieldCheck className="size-6" aria-hidden /></div>
                <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('dp.password.title')}</h1>
                <p className="mt-1 text-[15px] text-ink-3">{forced ? t('dp.password.forced') : t('dp.password.voluntary')}</p>
            </div>
            <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-6 shadow-md" noValidate>
                <Input label={t('dp.password.current')} type="password" autoComplete="current-password" value={data.current_password} onChange={(e) => setData('current_password', e.target.value)} error={errors.current_password} required data-testid="pw-current" />
                <Input label={t('dp.password.new')} type="password" autoComplete="new-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} hint={t('dp.password.rules', { n: rules.min_length })} required data-testid="pw-new" />
                <Input label={t('dp.password.confirm')} type="password" autoComplete="new-password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} required data-testid="pw-confirm" />
                <Button type="submit" variant="primary" size="lg" loading={processing} data-testid="pw-submit">{t('dp.password.submit')}</Button>
            </form>
        </DoctorShell>
    );
}
