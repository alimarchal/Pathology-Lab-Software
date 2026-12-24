import type { FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';
import GuestLayout from '@/layouts/GuestLayout';
import { useI18n } from '@/lib/i18n';

/** Second step of signing in when two-factor is on: a code from the app, or a recovery code. */
export default function TwoFactorChallenge() {
    const { t } = useI18n();
    const { data, setData, post, processing, errors } = useForm({ code: '' });
    const submit = (e: FormEvent) => { e.preventDefault(); post('/two-factor-challenge'); };

    return (
        <GuestLayout title={t('lg.codeTitle')} subtitle={t('lg.codeSub')}>
            <form onSubmit={submit} className="flex flex-col gap-4">
                <Input label={t('lg.code')} dir="ltr" autoComplete="one-time-code" autoFocus maxLength={20} value={data.code} onChange={(e) => setData('code', e.target.value)} error={errors.code} required data-testid="tf-challenge-code" />
                <Button type="submit" variant="primary" size="lg" className="w-full" loading={processing}>{t('lg.submit')}</Button>
                <Link href="/login" className="self-center rounded text-[14px] text-accent hover:underline">{t('lg.back')}</Link>
            </form>
        </GuestLayout>
    );
}
