import { Boxes, Building2, Users } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Card } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import type { PlanUsage } from '@/types/access';

interface Props {
    plan: PlanUsage & { modules: string[] };
    company: { name: string; currency: string; timezone: string; locale: string };
}

/** Settings > Company and plan: read-only usage against the plan, and the modules that are switched on. */
export default function Plan({ plan, company }: Props) {
    const { t } = useI18n();
    const usage = (u: { used: number; max: number | null }) => t('ia.plan.usage', { used: u.used, max: u.max ?? t('ia.plan.unlimited') });
    const on = plan.enabled_modules ?? plan.modules;
    return (
        <AppLayout title={t('ad.settings.i.plan')}>
            <p className="mb-5 max-w-2xl text-[15px] text-ink-2">{t('ad.settings.d.plan')}</p>
            <div className="grid gap-5 md:grid-cols-2">
                <Card className="p-5 sm:p-6">
                    <h2 className="mb-3 flex items-center gap-2 text-[15px] font-semibold text-ink"><Building2 className="size-4 text-ink-3" aria-hidden />{t('ia.plan.company')}</h2>
                    <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-[14px]">
                        <dt className="text-ink-3">{t('ia.plan.company')}</dt><dd className="text-ink">{company.name}</dd>
                        <dt className="text-ink-3">{t('ia.plan.currency')}</dt><dd className="ltr-iso text-ink">{company.currency}</dd>
                        <dt className="text-ink-3">{t('ia.plan.timezone')}</dt><dd className="ltr-iso text-ink">{company.timezone}</dd>
                    </dl>
                </Card>
                <Card className="p-5 sm:p-6">
                    <h2 className="mb-3 flex items-center gap-2 text-[15px] font-semibold text-ink"><Users className="size-4 text-ink-3" aria-hidden />{t('ia.plan.users')}</h2>
                    <p className="text-2xl font-semibold tabular-nums text-ink">{usage(plan.users)}</p>
                    <h2 className="mt-5 mb-1 flex items-center gap-2 text-[15px] font-semibold text-ink"><Building2 className="size-4 text-ink-3" aria-hidden />{t('ia.plan.branches')}</h2>
                    <p className="text-2xl font-semibold tabular-nums text-ink">{usage(plan.branches)}</p>
                </Card>
                <Card className="p-5 sm:p-6 md:col-span-2">
                    <h2 className="mb-3 flex items-center gap-2 text-[15px] font-semibold text-ink"><Boxes className="size-4 text-ink-3" aria-hidden />{t('ia.plan.modules')}</h2>
                    {plan.enabled_modules === null ? <p className="mb-3 text-[14px] text-ink-2">{t('ia.plan.allModules')}</p> : null}
                    <ul className="flex flex-wrap gap-2">{on.map((m) => <li key={m}><Badge tone="accent"><span className="ltr-iso">{m}</span></Badge></li>)}</ul>
                    <p className="mt-4 text-[13px] text-ink-3">{t('ia.plan.hint')}</p>
                </Card>
            </div>
        </AppLayout>
    );
}
