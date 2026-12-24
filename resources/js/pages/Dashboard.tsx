import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { Attention } from '@/components/dashboard/Attention';
import { MoneyChart, OrdersChart } from '@/components/dashboard/Charts';
import { Insights } from '@/components/dashboard/Insights';
import { LatestOrders, WaitingList } from '@/components/dashboard/ShortList';
import { Tiles } from '@/components/dashboard/Tiles';
import { dayLong } from '@/components/dashboard/format';
import type { DashboardStats, RangeCoverage, SignoffHint } from '@/components/dashboard/types';
import { EmptyState, Select, useToast } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { SharedProps } from '@/types/shared';

interface Branch {
    id: string;
    name: string;
}

interface Props {
    stats: DashboardStats;
    branches: Branch[];
    missing_prices?: number | null;
    range_coverage?: RangeCoverage | null;
    clinical_signoff?: SignoffHint | null;
}

/** Two per row; a last one without a partner takes the full width. */
const GRID = 'grid grid-cols-1 gap-4 empty:hidden xl:grid-cols-2 xl:[&>*:last-child:nth-child(odd)]:col-span-2';

export default function Dashboard({ stats, branches, missing_prices, range_coverage, clinical_signoff }: Props) {
    const { t } = useI18n();
    const { activity, revenue } = stats.sections;
    const { orders, approvals } = stats.lists;
    const branch = branches.find((b) => b.id === stats.branch_id)?.name ?? t('dash.allBranches');
    const nothing = stats.tiles.length === 0 && !activity && !orders && !approvals;

    return (
        <AppLayout title={t('nav.i.dashboard')} subtitle={<><bdi>{branch}</bdi> · <bdi>{dayLong(stats.today)}</bdi></>} actions={branches.length > 1 ? <BranchPicker value={stats.branch_id} branches={branches} /> : undefined}>
            <div className="flex flex-col gap-4">
                {nothing ? <EmptyState icon={FlaskConical} title={t('dash.emptyTitle')} description={t('dash.emptyHint')} /> : null}
                <Tiles tiles={stats.tiles} />
                <Attention tiles={stats.attention} missingPrices={missing_prices} ranges={range_coverage} signoff={clinical_signoff} />
                <div className={GRID}>
                    {activity && revenue ? <MoneyChart activity={activity} revenue={revenue} /> : null}
                    {activity?.orders ? <OrdersChart activity={activity} total={activity.orders} /> : null}
                    {approvals ? <WaitingList approvals={approvals} /> : null}
                    {orders ? <LatestOrders orders={orders} /> : null}
                </div>
                {stats.can.operations || stats.can.money ? <Insights key={`${stats.branch_id}`} stats={stats} /> : null}
            </div>
        </AppLayout>
    );
}

/**
 * Same choice as the branch switcher in the sidebar, so a tile and the list it opens always count the same branch. People without `branches.view_all`
 * cannot switch the whole app to "all"; for them "all my branches" is a view of this page only.
 */
function BranchPicker({ value, branches }: { value: string | null; branches: Branch[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const [busy, setBusy] = useState(false);
    const current = usePage<SharedProps>().props.auth?.branch.current?.id ?? null;

    const choose = (id: string) => {
        if (id === '' && !can('branches.view_all')) {
            router.get('/dashboard', { branch_id: 'all' }, { preserveScroll: true });
            return;
        }
        if ((id || null) === current) {
            router.get('/dashboard', {}, { preserveScroll: true });
            return;
        }
        setBusy(true);
        router.post('/branch/switch', { branch_id: id || null }, {
            preserveScroll: true,
            onSuccess: () => { if (window.location.search !== '') router.get('/dashboard', {}, { preserveScroll: true, replace: true }); },
            onError: (e) => toast.error(Object.values(e)[0] ?? t('common.error')),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <div className="w-full sm:w-52 [&_label]:sr-only">
            <Select label={t('dash.branch')} value={value ?? ''} disabled={busy} onChange={(e) => choose(e.target.value)} options={[{ value: '', label: t('dash.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} />
        </div>
    );
}
