import { Fragment, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { Attention } from '@/components/dashboard/Attention';
import { TrendChart } from '@/components/dashboard/Charts';
import { Insights } from '@/components/dashboard/Insights';
import { LatestOrders, WaitingList } from '@/components/dashboard/ShortList';
import { Tiles } from '@/components/dashboard/Tiles';
import { dayLong } from '@/components/dashboard/format';
import type { DashboardStats, RangeCoverage, SignoffHint } from '@/components/dashboard/types';
import { EmptyState, Select, useToast } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { cn } from '@/lib/cn';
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

/** On a small screen the work waiting comes before the chart. */
const WORK_FIRST = 'max-xl:[&>*:last-child]:order-first';
/** Two thirds beside one third, on both rows, so the columns line up; a card without a partner takes the full width. */
const GRID = 'grid grid-cols-1 gap-4 empty:hidden xl:grid-cols-3 xl:[&>*:first-child]:col-span-2 xl:[&>*:only-child]:col-span-3';

export default function Dashboard({ stats, branches, missing_prices, range_coverage, clinical_signoff }: Props) {
    const { t } = useI18n();
    const { activity, revenue } = stats.sections;
    const { orders, queue } = stats.lists;
    const branch = branches.find((b) => b.id === stats.branch_id)?.name ?? t('dash.allBranches');
    const waits = stats.work.length + stats.attention.length > 0 || Boolean(missing_prices) || Boolean(clinical_signoff) || Boolean(range_coverage);
    const nothing = stats.tiles.length === 0 && !activity && !orders && !queue && !waits;
    const picker = branches.length > 1;

    // whoever runs the lab starts with the money, everyone else with the work of their own step
    const trend = activity ? <TrendChart activity={activity} revenue={revenue} /> : null;
    const waiting = queue ? <WaitingList queue={queue} /> : null;
    const latest = orders ? <LatestOrders orders={orders} /> : null;
    const [lead, ...rest] = (revenue ? [trend, waiting, latest] : queue ? [waiting, trend, latest] : [latest, trend]).filter((x) => x !== null);

    return (
        <AppLayout title={t('nav.i.dashboard')} subtitle={<>{picker ? null : <><bdi>{branch}</bdi> · </>}<bdi>{dayLong(stats.today)}</bdi></>} actions={picker ? <BranchPicker value={stats.branch_id} branches={branches} /> : undefined}>
            <div className="flex flex-col gap-4">
                {nothing ? <EmptyState icon={FlaskConical} title={t('dash.emptyTitle')} description={t('dash.emptyHint')} /> : null}
                <Tiles tiles={stats.tiles} />
                <div className={cn(GRID, revenue && WORK_FIRST)}>
                    {lead}
                    {waits ? <Attention work={stats.work} attention={stats.attention} missingPrices={missing_prices} ranges={range_coverage} signoff={clinical_signoff} /> : null}
                </div>
                <div className={GRID}>{rest.map((x, i) => <Fragment key={i}>{x}</Fragment>)}</div>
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
