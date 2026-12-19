import { useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { Input, Switch } from '@/components/ui';
import { SaveBar, SettingRow, SettingsSection, SettingsShell } from '@/components/settings';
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

    const dirty = alertDays !== String(settings.alert_days) || preDays !== String(settings.preauth_validity_days) || winDays !== String(settings.submission_window_days);
    const save = () => act('put', '/settings/insurance', { alert_days: Number(alertDays), preauth_validity_days: Number(preDays), submission_window_days: Number(winDays) });
    const discard = () => { setAlert(String(settings.alert_days)); setPre(String(settings.preauth_validity_days)); setWin(String(settings.submission_window_days)); };

    return (
        <AppLayout title={t('ins.settings.title')}>
            <SettingsShell title={t('ins.settings.title')} description={t('ins.settings.lead')}>
                <SettingsSection title={t('ins.settings.switch')} description={settings.enabled ? t('ins.settings.onHint') : t('ins.settings.offHint')}>
                    <SettingRow title={settings.enabled ? t('ins.settings.on') : t('ins.settings.off')} control={<Switch checked={settings.enabled} disabled={busy || !settings.plan_allows} label={t('ins.settings.switch')} data-testid="insurance-switch" onChange={(v) => void act('put', '/settings/insurance', { enabled: v })} />}>
                        {!settings.plan_allows ? <p role="alert" className="mt-2 rounded-xl bg-warning-soft px-3 py-2 text-[13px] text-warning">{t('ins.settings.plan')}</p> : null}
                    </SettingRow>
                </SettingsSection>
                <SettingsSection title={t('ins.settings.defaults')}>
                    <form className="grid gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                        <Input type="number" min={1} max={60} label={t('ins.settings.alertDays')} hint={t('ins.settings.alertDaysHint')} value={alertDays} onChange={(e) => setAlert(e.target.value)} error={errors.alert_days} />
                        <Input type="number" min={1} max={180} label={t('ins.settings.preDays')} hint={t('ins.settings.preDaysHint')} value={preDays} onChange={(e) => setPre(e.target.value)} error={errors.preauth_validity_days} />
                        <Input type="number" min={1} max={365} label={t('ins.settings.winDays')} hint={t('ins.settings.winDaysHint')} value={winDays} onChange={(e) => setWin(e.target.value)} error={errors.submission_window_days} />
                        <button type="submit" className="sr-only">{t('ins.save')}</button>
                    </form>
                </SettingsSection>
                <SaveBar dirty={dirty} busy={busy} onSave={() => void save()} onDiscard={discard} />
            </SettingsShell>
        </AppLayout>
    );
}
