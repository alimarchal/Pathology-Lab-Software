import type { ReactNode } from 'react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Badge, SettingRow, SettingsGroup } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { PlanUsage } from '@/types/access';

interface Props {
    plan: PlanUsage & { modules: string[] };
    company: { name: string; currency: string; timezone: string; locale: string };
}

/** Settings > Company and plan: read-only usage against the plan, and the modules that are switched on. */
export default function Plan({ plan, company }: Props) {
    const { t } = useI18n();
    const usage = (u: { used: number; max: number | null }) => t('ia.plan.usage', { used: u.used, max: u.max ?? t('ia.plan.unlimited') });
    const row = (label: string, value: ReactNode) => <SettingRow label={label}><p className="text-[14px] text-ink-2 sm:text-end">{value}</p></SettingRow>;
    return (
        <SettingsLayout title={t('ad.settings.i.plan')} narrow>
            <div className="flex flex-col gap-6">
                <SettingsGroup title={t('ia.plan.company')}>
                    {row(t('ad.f.name'), company.name)}
                    {row(t('ia.plan.currency'), <span className="ltr-iso">{company.currency}</span>)}
                    {row(t('ia.plan.timezone'), <span className="ltr-iso">{company.timezone}</span>)}
                </SettingsGroup>
                <SettingsGroup title={t('ia.plan.plan')} footer={t('ia.plan.hint')}>
                    {row(t('ia.plan.users'), usage(plan.users))}
                    {row(t('ia.plan.branches'), usage(plan.branches))}
                    <SettingRow label={t('ia.plan.modules')} help={plan.enabled_modules === null ? t('ia.plan.allModules') : undefined} stacked>
                        <ul className="flex flex-wrap gap-1.5">{(plan.enabled_modules ?? plan.modules).map((m) => <li key={m}><Badge>{t(`pt.module.${m}` as MessageKey)}</Badge></li>)}</ul>
                    </SettingRow>
                </SettingsGroup>
            </div>
        </SettingsLayout>
    );
}
