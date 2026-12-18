import { useState, type FormEvent } from 'react';
import { useForm, usePage } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';
import { PortalShell } from '@/components/lab/PortalShell';
import { CodeHelp } from '@/components/portal/CodeHelp';
import { useI18n } from '@/lib/i18n';
import { portalMessage } from '@/lib/portalError';
import type { SharedProps } from '@/types/shared';

const big = 'h-12 text-base!';

export default function PortalLogin() {
    const { t } = useI18n();
    const flash = usePage<SharedProps>().props.flash;
    const { data, setData, post, processing, errors } = useForm({ login: '', password: '', otp: '', second_check: '' });
    // the first-sign-in question appears only when the server asks for it (a temporary password that was never changed); it never shows to returning patients
    const [askSecond, setAskSecond] = useState(false);
    const needSecond = askSecond || !!errors.second_check;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        post('/portal/login', { onError: (errs) => { if (errs.second_check) setAskSecond(true); } });
    };
    const notice = portalMessage(flash?.error ?? undefined);
    return (
        <PortalShell title={t('portal.login.title')}>
            <div className="mb-6 text-center">
                <h1 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">{t('portal.login.title')}</h1>
                <p className="mt-1 text-[15px] text-ink-3">{t('portal.login.subtitle')}</p>
            </div>
            {notice ? <p role="status" className="mb-4 rounded-xl bg-warning-soft px-4 py-3 text-[15px] leading-6 text-ink" data-testid="portal-notice">{notice}</p> : null}
            <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-5 shadow-md sm:p-6" noValidate>
                <Input className={big} label={t('portal.login.username')} autoComplete="username" autoCapitalize="none" spellCheck={false} value={data.login} onChange={(e) => setData('login', e.target.value)} error={portalMessage(errors.login)} required data-testid="portal-login" />
                <Input className={big} label={t('portal.login.password')} type="password" autoComplete="current-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={portalMessage(errors.password)} required data-testid="portal-password" />
                {needSecond ? (
                    <Input className={big} label={t('pt.second.label')} hint={t('pt.second.hint')} autoComplete="off" inputMode="text" placeholder={t('pt.second.ph')} value={data.second_check} onChange={(e) => setData('second_check', e.target.value)} error={portalMessage(errors.second_check)} autoFocus data-testid="portal-second-check" />
                ) : null}
                {errors.otp ? <Input className={big} label={t('portal.login.otp')} inputMode="numeric" autoComplete="one-time-code" value={data.otp} onChange={(e) => setData('otp', e.target.value)} error={portalMessage(errors.otp)} autoFocus /> : null}
                <Button type="submit" variant="primary" size="lg" className="h-12 text-base!" loading={processing} data-testid="portal-submit">{t('portal.login.submit')}</Button>
                <p className="text-center text-[14px] leading-5 text-ink-3">{t('portal.login.help')}</p>
            </form>
            <div className="mt-4"><CodeHelp /></div>
        </PortalShell>
    );
}
