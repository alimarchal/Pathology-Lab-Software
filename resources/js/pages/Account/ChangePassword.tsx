import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Button, Input } from '@/components/ui';
import { Section } from '@/components/admin/kit';
import { useI18n } from '@/lib/i18n';

interface Props { forced: boolean; rules: { min_length: number; mixed_case: boolean; numbers: boolean } }

export default function ChangePassword({ forced, rules }: Props) {
    const { t } = useI18n();
    const { data, setData, put, processing, errors } = useForm({ current_password: '', password: '', password_confirmation: '' });
    const submit = (e: FormEvent) => { e.preventDefault(); put('/account/password'); };
    return (
        <AppLayout title={t('ad.settings.i.password')}>
            <div className="mx-auto max-w-xl">
                {forced ? <p role="status" className="mb-4 flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-sm text-ink"><ShieldCheck className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />{t('ad.pw.forced')}</p> : null}
                <Section title={t('ad.settings.i.password')} hint={t('ad.pw.rules', { n: rules.min_length })}>
                    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                        <Input label={t('ad.pw.current')} type="password" autoComplete="current-password" value={data.current_password} onChange={(e) => setData('current_password', e.target.value)} error={errors.current_password} required data-testid="pw-current" />
                        <Input label={t('ad.pw.new')} type="password" autoComplete="new-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} required data-testid="pw-new" />
                        <Input label={t('ad.pw.confirm')} type="password" autoComplete="new-password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} error={errors.password_confirmation} required data-testid="pw-confirm" />
                        <div className="flex justify-end"><Button type="submit" variant="primary" loading={processing} data-testid="pw-submit">{t('ad.pw.submit')}</Button></div>
                    </form>
                </Section>
            </div>
        </AppLayout>
    );
}
