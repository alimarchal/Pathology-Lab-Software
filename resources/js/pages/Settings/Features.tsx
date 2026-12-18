import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Card, Switch, useToast } from '@/components/ui';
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
            <p className="mb-6 max-w-2xl text-[15px] text-ink-2">{t('ft.intro')}</p>
            {!can_switch ? <p role="note" className="mb-5 rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('ft.ownerOnly')}</p> : null}
            <div className="grid grid-cols-1 gap-5 lg:grid-cols-2">
                <Card className="p-2" data-testid="feature-switches">
                    <ul>
                        {features.map((f) => (
                            <li key={f.key} className="flex min-h-14 items-center justify-between gap-4 rounded-xl px-4 py-3">
                                <span className="min-w-0">
                                    <span className="block text-[15px] font-medium text-ink">{t(`ft.f.${f.key}` as MessageKey)}</span>
                                    <span className="block text-[13px] text-ink-3">{t(`ft.h.${f.key}` as MessageKey)}</span>
                                </span>
                                <Switch checked={f.enabled} onChange={(v) => void flip(f.key, v)} label={t(`ft.f.${f.key}` as MessageKey)} disabled={!can_switch || busy === f.key} data-testid={`feature-${f.key}`} />
                            </li>
                        ))}
                    </ul>
                </Card>
                <Card className="p-2" data-testid="feature-integrations">
                    <h2 className="px-4 pt-3 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t('ft.int.title')}</h2>
                    <p className="px-4 pb-1 text-[13px] text-ink-3">{t('ft.int.hint')}</p>
                    <ul>
                        {integrations.map((i) => (
                            <li key={i.key}>
                                <Link href={i.href} className="group flex min-h-14 items-center justify-between gap-4 rounded-xl px-4 py-2 transition hover:bg-hover">
                                    <span className="min-w-0">
                                        <span className="block text-[15px] font-medium text-ink">{t(`ft.int.${i.key}` as MessageKey)}</span>
                                        <Badge tone={i.active ? 'success' : 'neutral'} dot>{i.active ? t('ft.int.active') : t('ft.int.inactive')}</Badge>
                                    </span>
                                    <span className="inline-flex items-center gap-1 text-[13px] text-accent">{t('ft.int.open')}<ChevronRight className="size-4 rtl:rotate-180" aria-hidden /></span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Card>
            </div>
        </AppLayout>
    );
}
