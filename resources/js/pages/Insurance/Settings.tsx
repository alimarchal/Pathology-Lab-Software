import { router } from '@inertiajs/react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { SettingRow, SettingsGroup, Switch } from '@/components/ui';
import { RowInput, SaveBar, useSettingsForm } from '@/components/settings/form';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface S { enabled: boolean; plan_allows: boolean; active: boolean; alert_days: number; preauth_validity_days: number; submission_window_days: number }
type Days = 'alert_days' | 'preauth_validity_days' | 'submission_window_days';
type Values = { enabled: boolean } & Record<Days, string>;

/** The owner's switch. Off by default: a lab that does not bill insurers never sees any of this. */
export default function Settings({ settings }: { settings: S }) {
    const { t } = useI18n();
    const form = useSettingsForm<Values>(
        async (changed) => {
            await api.put('/settings/insurance', Object.fromEntries(Object.entries(changed).map(([k, v]) => [k, typeof v === 'string' ? Number(v) : v])));
            router.reload(); // the menu follows the switch
        },
        { enabled: settings.enabled, alert_days: String(settings.alert_days), preauth_validity_days: String(settings.preauth_validity_days), submission_window_days: String(settings.submission_window_days) },
    );
    const { values: v, set, errors } = form;
    const rows: Array<{ key: Days; label: string; help: string }> = [
        { key: 'alert_days', label: t('ins.settings.alertDays'), help: t('ins.settings.alertDaysHint') },
        { key: 'preauth_validity_days', label: t('ins.settings.preDays'), help: t('ins.settings.preDaysHint') },
        { key: 'submission_window_days', label: t('ins.settings.winDays'), help: t('ins.settings.winDaysHint') },
    ];

    return (
        <SettingsLayout title={t('ins.settings.title')} narrow>
            <div className="flex flex-col gap-6">
                <SettingsGroup>
                    <SettingRow inline label={t('ins.settings.switch')} help={v.enabled ? t('ins.settings.onHint') : t('ins.settings.offHint')} error={errors.enabled}>
                        <Switch checked={v.enabled} disabled={!settings.plan_allows} label={t('ins.settings.switch')} data-testid="insurance-switch" onChange={(x) => set('enabled', x)} />
                    </SettingRow>
                    {!settings.plan_allows ? <p role="alert" className="px-4 py-3 text-[13px] text-warning sm:px-5">{t('ins.settings.plan')}</p> : null}
                </SettingsGroup>
                {v.enabled ? (
                    <SettingsGroup id="defaults" title={t('ins.settings.defaults')}>
                        {rows.map((r) => (
                            <SettingRow key={r.key} id={r.key} label={r.label} help={r.help} error={errors[r.key]}>
                                <RowInput type="number" inputMode="numeric" label={r.label} invalid={Boolean(errors[r.key])} value={v[r.key]} onChange={(x) => set(r.key, x)} />
                            </SettingRow>
                        ))}
                    </SettingsGroup>
                ) : null}
            </div>
            <SaveBar form={form} testId="insurance-save" />
        </SettingsLayout>
    );
}
