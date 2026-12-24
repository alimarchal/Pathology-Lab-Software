import type { FormEvent } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { Button, Checkbox, Input } from '@/components/ui';
import GuestLayout from '@/layouts/GuestLayout';
import { useI18n } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

export default function Login() {
    const { t } = useI18n();
    const flash = usePage<SharedProps>().props.flash;
    const { data, setData, post, processing, errors } = useForm({ email: '', password: '', remember: false });
    const submit = (e: FormEvent) => { e.preventDefault(); post('/login'); };

    return (
        <GuestLayout title={t('lg.title')} subtitle={t('lg.subtitle')}>
            {flash?.error ? <p role="alert" data-testid="login-flash-error" className="mb-4 rounded-xl bg-danger-soft px-4 py-3 text-[14px] text-danger">{flash.error}</p> : null}
            {flash?.success ? <p role="status" className="mb-4 rounded-xl bg-success-soft px-4 py-3 text-[14px] text-success">{flash.success}</p> : null}
            <form onSubmit={submit} className="flex flex-col gap-4">
                <Input label={t('lg.email')} type="email" dir="ltr" autoComplete="username" autoFocus value={data.email} onChange={(e) => setData('email', e.target.value)} required />
                <Input label={t('lg.password')} type="password" dir="ltr" autoComplete="current-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.email ?? errors.password} required />
                <Checkbox label={t('lg.remember')} checked={data.remember} onChange={(e) => setData('remember', e.target.checked)} />
                <Button type="submit" variant="primary" size="lg" className="w-full" loading={processing}>{t('lg.submit')}</Button>
                <Link href="/forgot-password" className="self-center rounded text-[14px] text-accent hover:underline">{t('lg.forgot')}</Link>
            </form>
        </GuestLayout>
    );
}
