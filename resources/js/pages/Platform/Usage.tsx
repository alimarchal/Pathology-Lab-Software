import PlatformLayout from '@/layouts/PlatformLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Stat } from '@/components/ui';
import { useApi } from '@/lib/accounting';
import { useLocalList } from '@/lib/admin/localList';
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

const NONE: Row[] = [];
const SORTERS = { name: (r: Row) => r.name, users: (r: Row) => r.users, branches: (r: Row) => r.branches, orders: (r: Row) => r.orders_30d, storage: (r: Row) => r.storage_bytes, login: (r: Row) => r.last_login_at ?? '' };
const match = (r: Row, f: Record<string, string>) => `${r.name} ${r.slug}`.toLocaleLowerCase().includes((f.q ?? '').trim().toLocaleLowerCase());

const num = (n: number): string => new Intl.NumberFormat('en-GB').format(n);

export default function Usage() {
    const { t } = useI18n();
    const { data, error, loading, reload } = useApi<Overview>('/platform/usage/data');
    const o = data?.data;
    const cap = (used: number, max: number | null): string => `${num(used)} / ${max === null ? t('qa.pf.unlimited') : num(max)}`;

    const { list, rows } = useLocalList(o?.companies ?? NONE, { sort: 'name', match, sorters: SORTERS });
    const filters: FilterDef[] = [{ key: 'q', type: 'text', label: t('qa.pf.search') }];
    const state = (r: Row) => (r.is_active ? t('qa.pf.active') : r.suspended ? t('pt.suspended') : t('qa.pf.inactive'));
    const n = (v: string) => <bdi dir="ltr" className="tabular-nums">{v}</bdi>;
    const columns: DataListColumn<Row>[] = [
        { key: 'name', header: t('qa.pf.company'), sortKey: 'name', required: true, card: 'title', cell: (r) => <span className="font-medium" data-testid={`usage-${r.slug}`}>{r.name}</span>, value: (r) => r.name },
        { key: 'users', header: t('qa.pf.users'), sortKey: 'users', align: 'end', cell: (r) => n(cap(r.users, r.max_users)), value: (r) => cap(r.users, r.max_users) },
        { key: 'branches', header: t('qa.pf.branches'), sortKey: 'branches', align: 'end', show: 'lg', cell: (r) => n(cap(r.branches, r.max_branches)), value: (r) => cap(r.branches, r.max_branches) },
        { key: 'orders', header: t('pt.usage.orders30'), sortKey: 'orders', align: 'end', cell: (r) => n(num(r.orders_30d)), value: (r) => r.orders_30d },
        { key: 'storage', header: t('pt.usage.storage'), sortKey: 'storage', align: 'end', cell: (r) => <span title={num(r.files)}>{n(bytes(r.storage_bytes))}</span>, value: (r) => bytes(r.storage_bytes) },
        { key: 'login', header: t('pt.usage.lastLogin'), sortKey: 'login', show: 'lg', cell: (r) => (r.last_login_at ? formatDate(r.last_login_at, true) : t('pt.usage.never')), value: (r) => r.last_login_at ?? '' },
        { key: 'state', header: t('qa.pf.status'), card: 'badge', cell: (r) => <Badge dot tone={r.is_active ? 'success' : r.suspended ? 'danger' : 'neutral'}>{state(r)}</Badge>, value: state },
    ];

    return (
        <PlatformLayout title={t('pt.usage.title')}>
            <div className="flex flex-col gap-5">
                {o ? (
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="usage-totals">
                        <Stat label={t('pt.usage.companies')} value={`${num(o.totals.active_companies)} / ${num(o.totals.companies)}`} hint={t('pt.usage.activeOfAll')} />
                        <Stat label={t('qa.pf.users')} value={num(o.totals.users)} hint={t('pt.usage.activeStaff')} />
                        <Stat label={t('pt.usage.orders30')} value={num(o.totals.orders_30d)} />
                        <Stat label={t('pt.usage.storage')} value={bytes(o.totals.storage_bytes)} hint={t('pt.usage.storageNote')} />
                    </div>
                ) : null}
                <div data-testid="usage-table">
                    <DataList<Row>
                        id="platform-usage" title={t('pt.usage.title')} list={{ ...list, loading, reload }} rows={rows} meta={null} rowKey={(r) => r.id} filters={filters} columns={columns}
                        searchKey="q" searchPlaceholder={t('qa.pf.search')} error={error?.message ?? null} emptyTitle={t('qa.pf.empty')} noServerPdf
                    />
                </div>
            </div>
        </PlatformLayout>
    );
}
