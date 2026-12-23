import { type FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import PlatformLayout from '@/layouts/PlatformLayout';
import { Button, Checkbox, Input, LinkButton, Select, SettingRow, SettingsGroup, Switch } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Props {
    modules: string[];
    timezones: string[];
    catalog_default: boolean;
}

export default function CreateCompany({ modules, timezones, catalog_default }: Props) {
    const { t } = useI18n();
    const form = useForm({
        name: '', slug: '', city: '', timezone: 'Asia/Karachi', currency: 'PKR',
        branch_name: '', branch_code: '', owner_name: '', owner_email: '', owner_phone: '',
        max_users: '', max_branches: '', all_modules: true, enabled_modules: modules as string[], seed_catalog: catalog_default,
    });
    const { data, setData, errors, processing } = form;

    const submit = (e: FormEvent): void => {
        e.preventDefault();
        form.transform((d) => {
            const { all_modules, ...rest } = d;
            return { ...rest, enabled_modules: all_modules ? null : d.enabled_modules, max_users: d.max_users === '' ? null : Number(d.max_users), max_branches: d.max_branches === '' ? null : Number(d.max_branches) };
        });
        form.post('/platform/companies');
    };
    const toggle = (m: string, on: boolean): void => setData('enabled_modules', on ? [...new Set([...data.enabled_modules, m])] : data.enabled_modules.filter((x) => x !== m));

    return (
        <PlatformLayout title={t('pt.create.title')} narrow>
            <form onSubmit={submit} className="flex flex-col gap-6" noValidate>
                <SettingsGroup title={t('pt.create.company')}>
                    <div className="grid grid-cols-1 gap-4 px-4 py-4 sm:grid-cols-2 sm:px-5">
                        <Input label={t('pt.create.name')} value={data.name} onChange={(e) => setData('name', e.target.value)} error={errors.name} required data-testid="cc-name" autoComplete="off" />
                        <Input label={t('pt.create.slug')} value={data.slug} onChange={(e) => setData('slug', e.target.value.toLowerCase())} error={errors.slug} hint={t('pt.create.slugHint')} data-testid="cc-slug" autoComplete="off" className="[&_input]:ltr-iso" />
                        <Input label={t('pt.create.city')} value={data.city} onChange={(e) => setData('city', e.target.value)} error={errors.city} />
                        <Input label={t('pt.create.currency')} value={data.currency} onChange={(e) => setData('currency', e.target.value.toUpperCase().slice(0, 3))} error={errors.currency} maxLength={3} />
                        <Select label={t('pt.create.timezone')} value={data.timezone} onChange={(e) => setData('timezone', e.target.value)} options={timezones.map((z) => ({ value: z, label: z }))} />
                    </div>
                </SettingsGroup>

                <SettingsGroup title={t('pt.create.owner')} footer={t('pt.create.passwordNote')}>
                    <div className="grid grid-cols-1 gap-4 px-4 py-4 sm:grid-cols-2 sm:px-5">
                        <Input label={t('pt.create.ownerName')} value={data.owner_name} onChange={(e) => setData('owner_name', e.target.value)} error={errors.owner_name} required data-testid="cc-owner-name" autoComplete="off" />
                        <Input label={t('pt.create.ownerEmail')} type="email" value={data.owner_email} onChange={(e) => setData('owner_email', e.target.value)} error={errors.owner_email} required data-testid="cc-owner-email" autoComplete="off" />
                        <Input label={t('pt.create.ownerPhone')} type="tel" value={data.owner_phone} onChange={(e) => setData('owner_phone', e.target.value)} error={errors.owner_phone} autoComplete="off" />
                    </div>
                </SettingsGroup>

                <SettingsGroup title={t('pt.create.branch')}>
                    <div className="grid grid-cols-1 gap-4 px-4 py-4 sm:grid-cols-2 sm:px-5">
                        <Input label={t('pt.create.branchName')} value={data.branch_name} onChange={(e) => setData('branch_name', e.target.value)} placeholder="Main Branch" error={errors.branch_name} />
                        <Input label={t('pt.create.branchCode')} value={data.branch_code} onChange={(e) => setData('branch_code', e.target.value.toUpperCase())} placeholder="MAIN" error={errors.branch_code} maxLength={20} />
                    </div>
                </SettingsGroup>

                <SettingsGroup title={t('pt.create.plan')}>
                    <div className="grid grid-cols-1 gap-4 px-4 py-4 sm:grid-cols-2 sm:px-5">
                        <Input label={t('pt.plan.maxUsers')} type="number" inputMode="numeric" min={1} value={data.max_users} onChange={(e) => setData('max_users', e.target.value)} error={errors.max_users} hint={t('pt.create.emptyUnlimited')} data-testid="cc-max-users" />
                        <Input label={t('pt.plan.maxBranches')} type="number" inputMode="numeric" min={1} value={data.max_branches} onChange={(e) => setData('max_branches', e.target.value)} error={errors.max_branches} hint={t('pt.create.emptyUnlimited')} data-testid="cc-max-branches" />
                    </div>
                    <SettingRow inline label={t('pt.plan.allModules')}><Switch checked={data.all_modules} onChange={(v) => setData('all_modules', v)} label={t('pt.plan.allModules')} data-testid="cc-all-modules" /></SettingRow>
                    {!data.all_modules ? (
                        <div className="grid grid-cols-1 gap-2 px-4 py-4 sm:grid-cols-2 sm:px-5">
                            {modules.map((m) => <Checkbox key={m} label={t(`pt.module.${m}` as MessageKey)} checked={data.enabled_modules.includes(m)} onChange={(e) => toggle(m, e.target.checked)} />)}
                        </div>
                    ) : null}
                    <SettingRow inline label={t('pt.create.seedCatalog')} help={t('pt.create.seedHint')}><Switch checked={data.seed_catalog} onChange={(v) => setData('seed_catalog', v)} label={t('pt.create.seedCatalog')} data-testid="cc-seed-catalog" /></SettingRow>
                </SettingsGroup>

                <div className="flex flex-wrap items-center justify-end gap-2">
                    <LinkButton href="/platform" variant="ghost">{t('common.cancel')}</LinkButton>
                    <Button type="submit" variant="primary" loading={processing} data-testid="cc-submit">{t('pt.create.submit')}</Button>
                </div>
            </form>
        </PlatformLayout>
    );
}
