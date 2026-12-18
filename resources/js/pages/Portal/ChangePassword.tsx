import type { FormEvent } from 'react';
import { Link, useForm } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import { Button, Input } from '@/components/ui';
import { PortalShell } from '@/components/lab/PortalShell';
import { useI18n } from '@/lib/i18n';

interface Props {
    forced: boolean;
    rules: { min_length: number; mixed_case: boolean; numbers: boolean };
}

export default function PortalChangePassword({ forced, rules }: Props) {
    const { t } = useI18n();
    const { data, setData, put, processing, errors } = useForm({ current_password: '', password: '', password_confirmation: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        put('/portal/password');
    };
    return (
        <PortalShell title={t('portal.password.title')} logout>
            <div className="mb-6 text-center">
                <div className="mx-auto mb-3 grid size-12 place-items-center rounded-2xl bg-accent-soft text-accent"><ShieldCheck className="size-6" aria-hidden /></div>
                <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('portal.password.title')}</h1>
                <p className="mt-1 text-[15px] text-ink-3">{forced ? t('portal.password.forced') : t('portal.password.voluntary')}</p>
            </div>
            <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-6 shadow-md" noValidate>
                <Input className="h-12 text-base!" label={t('portal.password.current')} type="password" autoComplete="current-password" value={data.current_password} onChange={(e) => setData('current_password', e.target.value)} error={errors.current_password} required data-testid="pw-current" />
                <Input className="h-12 text-base!" label={t('portal.password.new')} type="password" autoComplete="new-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} hint={t('portal.password.rules', { n: rules.min_length })} required data-testid="pw-new" />
                <Input className="h-12 text-base!" label={t('portal.password.confirm')} type="password" autoComplete="new-password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} required data-testid="pw-confirm" />
                <Button type="submit" variant="primary" size="lg" className="h-12 text-base!" loading={processing} data-testid="pw-submit">{t('portal.password.submit')}</Button>
            </form>
            {!forced ? <div className="mt-4 text-center"><Link href="/portal" className="inline-flex h-11 items-center text-[15px] font-medium text-accent">{t('pt.rep.back')}</Link></div> : null}
        </PortalShell>
    );
}
