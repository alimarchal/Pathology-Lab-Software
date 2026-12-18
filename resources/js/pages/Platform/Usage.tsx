import { Building2, Database, FileStack, Users } from 'lucide-react';
import PlatformLayout from '@/layouts/PlatformLayout';
import { ErrorBox, SkeletonBlock, Stat } from '@/components/books/kit';
import { Badge, Card, EmptyState } from '@/components/ui';
import { useApi } from '@/lib/accounting';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Row {
    id: string;
    name: string;
    slug: string;
    is_active: boolean;
    suspended: boolean;
    users: number;
    max_users: number | null;
    branches: number;
    max_branches: number | null;
    orders_30d: number;
    storage_bytes: number;
    files: number;
    last_login_at: string | null;
}

interface Overview {
    data: { totals: { companies: number; active_companies: number; users: number; branches: number; orders_30d: number; storage_bytes: number }; companies: Row[] };
}

export function bytes(n: number): string {
    if (n < 1024) return `${n} B`;
    const units = ['KB', 'MB', 'GB', 'TB'];
    let v = n / 1024;
    let i = 0;
    while (v >= 1024 && i < units.length - 1) {
        v /= 1024;
        i++;
    }
    return `${v.toFixed(v >= 100 ? 0 : 1)} ${units[i]}`;
}

const num = (n: number): string => new Intl.NumberFormat('en-GB').format(n);

export default function Usage() {
    const { t } = useI18n();
    const { data, error, loading, reload } = useApi<Overview>('/platform/usage/data');
    const o = data?.data;
    const cap = (used: number, max: number | null): string => `${num(used)} / ${max === null ? t('qa.pf.unlimited') : num(max)}`;

    return (
        <PlatformLayout title={t('pt.usage.title')}>
            <div className="mb-5">
                <h1 className="text-xl font-semibold text-ink">{t('pt.usage.title')}</h1>
                <p className="max-w-3xl text-[14px] text-ink-2">{t('pt.usage.intro')}</p>
            </div>
            {error ? <ErrorBox error={error} onRetry={reload} /> : !o || loading ? (
                <Card><SkeletonBlock rows={7} /></Card>
            ) : (
                <div className="flex flex-col gap-5">
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="usage-totals">
                        <Stat label={t('pt.usage.companies')} value={<span className="ltr-iso">{num(o.totals.active_companies)}<span className="text-[15px] font-normal text-ink-3"> / {num(o.totals.companies)}</span></span>} note={t('pt.usage.activeOfAll')} />
                        <Stat label={t('qa.pf.users')} value={<span className="ltr-iso">{num(o.totals.users)}</span>} note={t('pt.usage.activeStaff')} />
                        <Stat label={t('pt.usage.orders30')} value={<span className="ltr-iso">{num(o.totals.orders_30d)}</span>} note={t('pt.usage.allCompanies')} />
                        <Stat label={t('pt.usage.storage')} value={<span className="ltr-iso">{bytes(o.totals.storage_bytes)}</span>} note={t('pt.usage.storageNote')} />
                    </div>
                    {o.companies.length === 0 ? (
                        <Card><EmptyState icon={Building2} title={t('qa.pf.empty')} description="" /></Card>
                    ) : (
                        <div className="overflow-x-auto rounded-2xl bg-surface shadow-sm" data-testid="usage-table">
                            <table className="w-full min-w-[720px] border-collapse text-[14px]">
                                <caption className="sr-only">{t('pt.usage.title')}</caption>
                                <thead>
                                    <tr className="border-b border-line text-[12px] tracking-wide text-ink-3 uppercase">
                                        <th scope="col" className="px-4 py-3 text-start font-semibold">{t('qa.pf.company')}</th>
                                        <th scope="col" className="px-4 py-3 text-end font-semibold"><Users className="me-1 inline size-3.5" aria-hidden />{t('qa.pf.users')}</th>
                                        <th scope="col" className="px-4 py-3 text-end font-semibold">{t('qa.pf.branches')}</th>
                                        <th scope="col" className="px-4 py-3 text-end font-semibold">{t('pt.usage.orders30')}</th>
                                        <th scope="col" className="px-4 py-3 text-end font-semibold"><Database className="me-1 inline size-3.5" aria-hidden />{t('pt.usage.storage')}</th>
                                        <th scope="col" className="px-4 py-3 text-start font-semibold">{t('pt.usage.lastLogin')}</th>
                                        <th scope="col" className="px-4 py-3 text-start font-semibold">{t('qa.pf.status')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {o.companies.map((r) => (
                                        <tr key={r.id} className="border-b border-line last:border-0" data-testid={`usage-${r.slug}`}>
                                            <td className="px-4 py-2.5 font-medium text-ink">{r.name}<span className="ltr-iso block text-[12px] font-normal text-ink-3">{r.slug}</span></td>
                                            <td className="num px-4 py-2.5 text-end tabular-nums"><bdi dir="ltr">{cap(r.users, r.max_users)}</bdi></td>
                                            <td className="num px-4 py-2.5 text-end tabular-nums"><bdi dir="ltr">{cap(r.branches, r.max_branches)}</bdi></td>
                                            <td className="num px-4 py-2.5 text-end tabular-nums"><bdi dir="ltr">{num(r.orders_30d)}</bdi></td>
                                            <td className="num px-4 py-2.5 text-end tabular-nums"><bdi dir="ltr">{bytes(r.storage_bytes)}</bdi><span className="block text-[12px] text-ink-3"><FileStack className="me-1 inline size-3" aria-hidden /><bdi dir="ltr">{num(r.files)}</bdi></span></td>
                                            <td className="px-4 py-2.5 whitespace-nowrap text-ink-2">{r.last_login_at ? formatDate(r.last_login_at, true) : t('pt.usage.never')}</td>
                                            <td className="px-4 py-2.5"><Badge tone={r.is_active ? 'success' : r.suspended ? 'danger' : 'neutral'}>{r.is_active ? t('qa.pf.active') : r.suspended ? t('pt.suspended') : t('qa.pf.inactive')}</Badge></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            )}
        </PlatformLayout>
    );
}
