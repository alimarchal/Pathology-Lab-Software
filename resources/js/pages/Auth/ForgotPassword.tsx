import type { FormEvent } from 'react';
import { Link, useForm, usePage } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';
import GuestLayout from '@/layouts/GuestLayout';
import { useI18n } from '@/lib/i18n';

export default function ForgotPassword() {
    const { t } = useI18n();
    const { flash } = usePage<{ flash?: { success?: string } }>().props;
    const { data, setData, post, processing, errors } = useForm({ email: '' });
    const submit = (e: FormEvent) => { e.preventDefault(); post('/forgot-password'); };

    return (
        <GuestLayout title={t('lg.forgotTitle')} subtitle={t('lg.forgotSub')}>
            {flash?.success ? <p role="status" className="mb-4 rounded-xl bg-success-soft px-4 py-3 text-[14px] text-success">{flash.success}</p> : null}
            <form onSubmit={submit} className="flex flex-col gap-4">
                <Input label={t('lg.email')} type="email" dir="ltr" autoComplete="username" autoFocus value={data.email} onChange={(e) => setData('email', e.target.value)} error={errors.email} required />
                <Button type="submit" variant="primary" size="lg" className="w-full" loading={processing}>{t('lg.sendLink')}</Button>
                <Link href="/login" className="self-center rounded text-[14px] text-accent hover:underline">{t('lg.back')}</Link>
            </form>
            <p className="mt-6 text-center text-[13px] text-ink-3">{t('lg.patients')}</p>
        </GuestLayout>
    );
}
