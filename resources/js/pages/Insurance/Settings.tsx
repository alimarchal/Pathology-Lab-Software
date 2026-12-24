import { useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { Button, SettingRow, SettingsGroup, Switch } from '@/components/ui';
import { controlClass } from '@/components/ui/Field';
import { useAct } from '@/lib/insurance';
import { useI18n } from '@/lib/i18n';

interface S { enabled: boolean; plan_allows: boolean; active: boolean; alert_days: number; preauth_validity_days: number; submission_window_days: number }

/** The owner's switch. Off by default: a lab that does not bill insurers never sees any of this. */
export default function Settings({ settings }: { settings: S }) {
    const { t } = useI18n();
    const { act, busy, errors } = useAct(() => router.reload());
    const [days, setDays] = useState({ alert_days: String(settings.alert_days), preauth_validity_days: String(settings.preauth_validity_days), submission_window_days: String(settings.submission_window_days) });
    const rows = [
        { key: 'alert_days', max: 60, label: t('ins.settings.alertDays'), help: t('ins.settings.alertDaysHint') },
        { key: 'preauth_validity_days', max: 180, label: t('ins.settings.preDays'), help: t('ins.settings.preDaysHint') },
        { key: 'submission_window_days', max: 365, label: t('ins.settings.winDays'), help: t('ins.settings.winDaysHint') },
    ] as const;
    const save = () => void act('put', '/settings/insurance', Object.fromEntries(Object.entries(days).map(([k, v]) => [k, Number(v)])));

    return (
        <AppLayout title={t('ins.settings.title')} narrow>
            <div className="flex flex-col gap-6">
                <SettingsGroup>
                    <SettingRow inline label={settings.enabled ? t('ins.settings.on') : t('ins.settings.off')} help={settings.enabled ? t('ins.settings.onHint') : t('ins.settings.offHint')}>
                        <Switch checked={settings.enabled} disabled={busy || !settings.plan_allows} label={t('ins.settings.switch')} data-testid="insurance-switch" onChange={(v) => void act('put', '/settings/insurance', { enabled: v })} />
                    </SettingRow>
                    {!settings.plan_allows ? <p role="alert" className="px-4 py-3 text-[13px] text-warning sm:px-5">{t('ins.settings.plan')}</p> : null}
                </SettingsGroup>
                {settings.enabled ? (
                    <form onSubmit={(e) => { e.preventDefault(); save(); }}>
                        <SettingsGroup title={t('ins.settings.defaults')}>
                            {rows.map((r) => (
                                <SettingRow key={r.key} label={r.label} help={r.help} error={errors[r.key]}>
                                    <input type="number" min={1} max={r.max} aria-label={r.label} aria-invalid={errors[r.key] ? true : undefined} value={days[r.key]} onChange={(e) => setDays({ ...days, [r.key]: e.target.value })} className={controlClass} />
                                </SettingRow>
                            ))}
                        </SettingsGroup>
                        <div className="mt-4 flex justify-end"><Button type="submit" variant="primary" loading={busy}>{t('ins.save')}</Button></div>
                    </form>
                ) : null}
            </div>
        </AppLayout>
    );
}
