import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';
import GuestLayout from '@/layouts/GuestLayout';
import { useI18n } from '@/lib/i18n';

export default function ResetPassword({ token, email }: { token: string; email: string }) {
    const { t } = useI18n();
    const { data, setData, post, processing, errors } = useForm({ token, email, password: '', password_confirmation: '' });
    const submit = (e: FormEvent) => { e.preventDefault(); post('/reset-password'); };

    return (
        <GuestLayout title={t('lg.newTitle')} subtitle={t('lg.newRules')}>
            <form onSubmit={submit} className="flex flex-col gap-4">
                <Input label={t('lg.email')} type="email" dir="ltr" autoComplete="username" value={data.email} onChange={(e) => setData('email', e.target.value)} error={errors.email} required />
                <Input label={t('ad.pw.new')} type="password" dir="ltr" autoComplete="new-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} required />
                <Input label={t('lg.repeat')} type="password" dir="ltr" autoComplete="new-password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} required />
                <Button type="submit" variant="primary" size="lg" className="w-full" loading={processing}>{t('ad.pw.submit')}</Button>
            </form>
        </GuestLayout>
    );
}
