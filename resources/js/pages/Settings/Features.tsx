import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, SettingRow, SettingsGroup, Switch, useToast } from '@/components/ui';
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
        <AppLayout title={t('ft.title')} narrow>
            <div className="flex flex-col gap-6">
                {!can_switch ? <p role="note" className="rounded-xl bg-warning-soft px-4 py-3 text-[13px] text-warning">{t('ft.ownerOnly')}</p> : null}
                <div data-testid="feature-switches">
                    <SettingsGroup footer={t('ft.keep')}>
                        {features.map((f) => (
                            <SettingRow key={f.key} inline label={t(`ft.f.${f.key}` as MessageKey)} help={t(`ft.h.${f.key}` as MessageKey)}>
                                <Switch checked={f.enabled} onChange={(v) => void flip(f.key, v)} label={t(`ft.f.${f.key}` as MessageKey)} disabled={!can_switch || busy === f.key} data-testid={`feature-${f.key}`} />
                            </SettingRow>
                        ))}
                    </SettingsGroup>
                </div>
                <div data-testid="feature-integrations">
                    <SettingsGroup title={t('ft.int.title')}>
                        {integrations.map((i) => (
                            <Link key={i.key} href={i.href} className="flex min-h-12 items-center gap-3 px-4 py-2 transition first:rounded-t-2xl last:rounded-b-2xl hover:bg-hover sm:px-5">
                                <span className="min-w-0 flex-1 text-[14px] font-medium text-ink">{t(`ft.int.${i.key}` as MessageKey)}</span>
                                <Badge tone={i.active ? 'success' : 'neutral'} dot>{i.active ? t('ft.int.active') : t('ft.int.inactive')}</Badge>
                                <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                            </Link>
                        ))}
                    </SettingsGroup>
                </div>
            </div>
        </AppLayout>
    );
}
