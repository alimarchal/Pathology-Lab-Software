import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Switch, useToast } from '@/components/ui';
import { SettingRow, SettingsSection, SettingsShell } from '@/components/settings';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Feature { key: string; enabled: boolean }
interface Integration { key: string; active: boolean; href: string }
interface Props { features: Feature[]; can_switch: boolean; integrations: Integration[] }

/** Settings > Features: the owner's switches. Off = gone from menus, search, forms and links everywhere (data is kept). */
export default function FeaturesPage({ features: initial, can_switch, integrations }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [features, setFeatures] = useState(initial);
    const [busy, setBusy] = useState<string | null>(null);

    const flip = async (key: string, enabled: boolean) => {
        setBusy(key);
        setFeatures((f) => f.map((x) => (x.key === key ? { ...x, enabled } : x)));
        try {
            await api.put('/settings/features', { feature: key, enabled });
            toast.success(t('ft.saved'));
            // menus, cards and search are server-built: reload shared props so the page behind reflects the switch at once
            window.setTimeout(() => window.location.reload(), 400);
        } catch {
            setFeatures((f) => f.map((x) => (x.key === key ? { ...x, enabled: !enabled } : x)));
            toast.error(t('common.error'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <AppLayout title={t('ft.title')}>
            <SettingsShell title={t('ft.title')} description={t('ft.intro')}>
                {!can_switch ? <p role="note" className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('ft.ownerOnly')}</p> : null}
                <SettingsSection title={t('ft.title')} data-testid="feature-switches">
                    <ul className="divide-y divide-line">
                        {features.map((f) => (
                            <li key={f.key} className="py-3 first:pt-0 last:pb-0">
                                <SettingRow
                                    title={t(`ft.f.${f.key}` as MessageKey)}
                                    hint={t(`ft.h.${f.key}` as MessageKey)}
                                    control={<Switch checked={f.enabled} onChange={(v) => void flip(f.key, v)} label={t(`ft.f.${f.key}` as MessageKey)} disabled={!can_switch || busy === f.key} data-testid={`feature-${f.key}`} />}
                                />
                            </li>
                        ))}
                    </ul>
                </SettingsSection>
                <SettingsSection title={t('ft.int.title')} description={t('ft.int.hint')} data-testid="feature-integrations">
                    <ul className="divide-y divide-line">
                        {integrations.map((i) => (
                            <li key={i.key}>
                                <Link href={i.href} className="group -mx-2 flex min-h-14 items-center justify-between gap-4 rounded-lg px-2 py-3 transition hover:bg-hover">
                                    <span className="min-w-0">
                                        <span className="mb-1 block text-[15px] font-medium text-ink">{t(`ft.int.${i.key}` as MessageKey)}</span>
                                        <Badge tone={i.active ? 'success' : 'neutral'} dot>{i.active ? t('ft.int.active') : t('ft.int.inactive')}</Badge>
                                    </span>
                                    <span className="inline-flex items-center gap-1 text-[13px] text-accent">{t('ft.int.open')}<ChevronRight className="size-4 rtl:rotate-180" aria-hidden /></span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </SettingsSection>
            </SettingsShell>
        </AppLayout>
    );
}
