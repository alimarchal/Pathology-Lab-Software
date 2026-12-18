import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';
import { PortalShell } from '@/components/lab/PortalShell';
import { useI18n } from '@/lib/i18n';

export default function PortalLogin() {
    const { t } = useI18n();
    const { data, setData, post, processing, errors } = useForm({ login: '', password: '', otp: '', second_check: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        post('/portal/login');
    };
    return (
        <PortalShell title={t('portal.login.title')}>
            <div className="mb-6 text-center">
                <h1 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">{t('portal.login.title')}</h1>
                <p className="mt-1 text-[15px] text-ink-3">{t('portal.login.subtitle')}</p>
            </div>
            <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-6 shadow-md" noValidate>
                <Input label={t('portal.login.username')} autoComplete="username" autoCapitalize="none" value={data.login} onChange={(e) => setData('login', e.target.value)} error={errors.login} required data-testid="portal-login" />
                <Input label={t('portal.login.password')} type="password" autoComplete="current-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} required data-testid="portal-password" />
                <Input label="Date of birth or last 4 phone digits (first sign-in only)" autoComplete="off" placeholder="DD/MM/YYYY or 1234" value={data.second_check} onChange={(e) => setData('second_check', e.target.value)} error={errors.second_check} data-testid="portal-second-check" />
                {errors.otp ? <Input label={t('portal.login.otp')} inputMode="numeric" autoComplete="one-time-code" value={data.otp} onChange={(e) => setData('otp', e.target.value)} error={errors.otp} /> : null}
                <Button type="submit" variant="primary" size="lg" loading={processing} data-testid="portal-submit">{t('portal.login.submit')}</Button>
                <p className="text-center text-[13px] text-ink-3">{t('portal.login.help')}</p>
            </form>
        </PortalShell>
    );
}
