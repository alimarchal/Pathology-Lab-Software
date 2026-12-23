import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { useI18n } from '@/lib/i18n';

export default function DoctorLogin() {
    const { t } = useI18n();
    const { data, setData, post, processing, errors } = useForm({ login: '', password: '', otp: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        post('/doctor/login');
    };
    return (
        <DoctorShell title={t('dp.login.title')} width="max-w-[440px]" bare>
            <div className="mb-6 text-center">
                <h1 className="text-[26px] leading-9 font-bold tracking-tight text-ink">{t('dp.login.title')}</h1>
                <p className="mt-1 text-[15px] text-ink-3">{t('dp.login.subtitle')}</p>
            </div>
            <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-5 shadow-sm sm:p-6" noValidate>
                <Input label={t('dp.login.username')} autoComplete="username" autoCapitalize="none" value={data.login} onChange={(e) => setData('login', e.target.value)} error={errors.login} required data-testid="doctor-login" />
                <Input label={t('dp.login.password')} type="password" autoComplete="current-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} required data-testid="doctor-password" />
                {errors.otp ? <Input label={t('dp.login.otp')} inputMode="numeric" autoComplete="one-time-code" value={data.otp} onChange={(e) => setData('otp', e.target.value)} error={errors.otp} /> : null}
                <Button type="submit" variant="primary" size="lg" loading={processing} data-testid="doctor-submit">{t('dp.login.submit')}</Button>
                <p className="text-center text-[13px] text-ink-3">{t('dp.login.help')}</p>
            </form>
        </DoctorShell>
    );
}
