import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ShieldPlus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Button, Input, Switch } from '@/components/ui';
import { Section } from '@/components/insurance/kit';
import { useAct } from '@/lib/insurance';
import { useI18n } from '@/lib/i18n';

interface S { enabled: boolean; plan_allows: boolean; active: boolean; alert_days: number; preauth_validity_days: number; submission_window_days: number }

/** The owner's switch. Off by default: a lab that does not bill insurers never sees any of this. */
export default function Settings({ settings }: { settings: S }) {
    const { t } = useI18n();
    const { act, busy, errors } = useAct(() => router.reload());
    const [alertDays, setAlert] = useState(String(settings.alert_days));
    const [preDays, setPre] = useState(String(settings.preauth_validity_days));
    const [winDays, setWin] = useState(String(settings.submission_window_days));

    return (
        <AppLayout title={t('ins.settings.title')}>
            <p className="mb-5 max-w-3xl text-[15px] text-ink-2">{t('ins.settings.lead')}</p>
            <Section title={t('ins.settings.switch')}>
                <div className="flex items-start justify-between gap-4">
                    <div className="min-w-0">
                        <p className="text-[15px] font-medium text-ink">{settings.enabled ? t('ins.settings.on') : t('ins.settings.off')}</p>
                        <p className="mt-1 text-[13px] text-ink-3">{settings.enabled ? t('ins.settings.onHint') : t('ins.settings.offHint')}</p>
                        {!settings.plan_allows ? <p role="alert" className="mt-2 rounded-xl bg-warning-soft px-3 py-2 text-[13px] text-warning">{t('ins.settings.plan')}</p> : null}
                    </div>
                    <Switch checked={settings.enabled} disabled={busy || !settings.plan_allows} label={t('ins.settings.switch')} data-testid="insurance-switch" onChange={(v) => void act('put', '/settings/insurance', { enabled: v })} />
                </div>
            </Section>
            <Section title={t('ins.settings.defaults')}>
                <form className="grid max-w-3xl gap-4 sm:grid-cols-3" onSubmit={(e) => { e.preventDefault(); void act('put', '/settings/insurance', { alert_days: Number(alertDays), preauth_validity_days: Number(preDays), submission_window_days: Number(winDays) }); }}>
                    <Input type="number" min={1} max={60} label={t('ins.settings.alertDays')} hint={t('ins.settings.alertDaysHint')} value={alertDays} onChange={(e) => setAlert(e.target.value)} error={errors.alert_days} />
                    <Input type="number" min={1} max={180} label={t('ins.settings.preDays')} hint={t('ins.settings.preDaysHint')} value={preDays} onChange={(e) => setPre(e.target.value)} error={errors.preauth_validity_days} />
                    <Input type="number" min={1} max={365} label={t('ins.settings.winDays')} hint={t('ins.settings.winDaysHint')} value={winDays} onChange={(e) => setWin(e.target.value)} error={errors.submission_window_days} />
                    <div className="sm:col-span-3"><Button type="submit" variant="primary" loading={busy} icon={<ShieldPlus className="size-4" aria-hidden />}>{t('ins.save')}</Button></div>
                </form>
            </Section>
        </AppLayout>
    );
}
