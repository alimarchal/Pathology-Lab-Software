import SettingsLayout from '@/layouts/SettingsLayout';
import { SettingRow, SettingsGroup, Switch } from '@/components/ui';
import { RowInput, SaveBar, useSettingsForm } from '@/components/settings/form';
import { useI18n, type MessageKey } from '@/lib/i18n';

const PROFILE = ['name', 'legal_name', 'phone', 'email', 'address', 'city', 'ntn'] as const;
const RULES = ['edit_hours', 'max_open_hours', 'home_collection_charge', 'require_sample_collected', 'portal_auto_issue', 'invoice_portal_credentials', 'print_portal_credentials', 'force_password_change'] as const;
type Values = Record<(typeof PROFILE)[number] | 'edit_hours' | 'max_open_hours' | 'home_collection_charge', string> & Record<'require_sample_collected' | 'portal_auto_issue' | 'invoice_portal_credentials' | 'print_portal_credentials' | 'force_password_change', boolean>;

interface Props {
    profile: Record<string, string | null>;
    settings: Record<string, unknown>;
    region: { currency: string; timezone: string };
}

const pick = (d: { profile: Record<string, unknown>; settings: Record<string, unknown> }): Values => ({
    ...Object.fromEntries(PROFILE.map((k) => [k, String(d.profile[k] ?? '')])),
    ...Object.fromEntries(RULES.map((k) => [k, typeof d.settings[k] === 'boolean' ? d.settings[k] : String(d.settings[k] ?? '')])),
}) as Values;

export default function General({ profile, settings, region }: Props) {
    const { t } = useI18n();
    const form = useSettingsForm<Values>('/settings/general', pick({ profile, settings }), (d) => pick(d as unknown as Props), (changed) => {
        const mine = Object.fromEntries(Object.entries(changed).filter(([k]) => (PROFILE as readonly string[]).includes(k)).map(([k, v]) => [k, v === '' ? null : v]));
        const rest = Object.fromEntries(Object.entries(changed).filter(([k]) => (RULES as readonly string[]).includes(k)));
        return { ...rest, ...(Object.keys(mine).length > 0 ? { profile: mine } : {}) };
    });
    const { values: v, set, errors } = form;
    const text = (k: (typeof PROFILE)[number], extra: { type?: string; inputMode?: 'tel' | 'email' } = {}) => {
        const label = t(`st.gen.${k}` as MessageKey);
        return <SettingRow key={k} id={k} label={label} error={errors[`profile.${k}`]}><RowInput label={label} value={v[k]} onChange={(x) => set(k, x)} invalid={Boolean(errors[`profile.${k}`])} {...extra} /></SettingRow>;
    };
    const toggle = (k: 'require_sample_collected' | 'portal_auto_issue' | 'invoice_portal_credentials' | 'print_portal_credentials' | 'force_password_change') => {
        const label = t(`st.gen.${k}` as MessageKey);
        return <SettingRow key={k} id={k} inline label={label} help={t(`st.gen.${k}.help` as MessageKey)}><Switch label={label} checked={v[k]} onChange={(x) => set(k, x)} data-testid={`st-${k}`} /></SettingRow>;
    };

    return (
        <SettingsLayout title={t('nav.s.general')}>
            <div className="grid items-start gap-6 2xl:grid-cols-2">
                <SettingsGroup id="profile" title={t('st.gen.profile')} description={t('st.gen.profileHelp')}>
                    {text('name')}
                    {text('legal_name')}
                    {text('phone', { inputMode: 'tel' })}
                    {text('email', { type: 'email', inputMode: 'email' })}
                    {text('address')}
                    {text('city')}
                    {text('ntn')}
                    <SettingRow id="region" label={t('st.gen.region')}><p className="text-sm text-ink-2 sm:text-end">{region.currency} · {region.timezone}</p></SettingRow>
                </SettingsGroup>
                <div className="flex min-w-0 flex-col gap-6">
                    <SettingsGroup id="counter" title={t('st.gen.counter')}>
                        <SettingRow id="edit_hours" label={t('st.gen.edit_hours')} help={t('st.gen.edit_hours.help')} error={errors.edit_hours}><RowInput label={t('st.gen.edit_hours')} value={v.edit_hours} onChange={(x) => set('edit_hours', x)} type="number" inputMode="numeric" unit={t('st.hours')} /></SettingRow>
                        <SettingRow id="max_open_hours" label={t('st.gen.max_open_hours')} help={t('st.gen.max_open_hours.help')} error={errors.max_open_hours}><RowInput label={t('st.gen.max_open_hours')} value={v.max_open_hours} onChange={(x) => set('max_open_hours', x)} type="number" inputMode="numeric" unit={t('st.hours')} /></SettingRow>
                        <SettingRow id="home_collection_charge" label={t('st.gen.home_collection_charge')} help={t('st.gen.home_collection_charge.help')} error={errors.home_collection_charge}><RowInput label={t('st.gen.home_collection_charge')} value={v.home_collection_charge} onChange={(x) => set('home_collection_charge', x)} inputMode="decimal" unit={region.currency} /></SettingRow>
                        {toggle('require_sample_collected')}
                    </SettingsGroup>
                    <SettingsGroup id="portal" title={t('st.gen.portal')}>
                        {toggle('portal_auto_issue')}
                        {toggle('invoice_portal_credentials')}
                        {toggle('print_portal_credentials')}
                        {toggle('force_password_change')}
                    </SettingsGroup>
                </div>
            </div>
            <SaveBar form={form} />
        </SettingsLayout>
    );
}
