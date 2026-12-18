import { useMemo } from 'react';
import { router } from '@inertiajs/react';
import { LogIn } from 'lucide-react';
import PlatformLayout from '@/layouts/PlatformLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Button } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

interface Row {
    id: string;
    name: string;
    slug: string;
    is_active: boolean;
    max_users: number | null;
    max_branches: number | null;
    enabled_modules: string[] | null;
    users_count: number;
    branches_count: number;
    created_at: string;
}

export default function Console() {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<Row>('/platform/companies', { defaults });
    const cap = (used: number, max: number | null) => (max === null ? `${used} / ${t('qa.pf.unlimited')}` : `${used} / ${max}`);
    const filters: FilterDef[] = [
        { key: 'is_active', type: 'select', label: t('qa.pf.status'), options: [{ value: '1', label: t('qa.pf.active') }, { value: '0', label: t('qa.pf.inactive') }] },
    ];
    const columns: DataListColumn<Row>[] = [
        { key: 'name', header: t('qa.pf.company'), sortKey: 'name', required: true, card: 'title', cell: (r) => <span className="font-medium">{r.name}</span>, value: (r) => r.name },
        { key: 'slug', header: 'Slug', show: 'lg', card: 'subtitle', cell: (r) => <span className="ltr-iso text-ink-2">{r.slug}</span>, value: (r) => r.slug },
        { key: 'plan', header: t('qa.pf.plan'), show: 'lg', cell: (r) => (r.enabled_modules === null ? t('qa.pf.unlimited') : `${r.enabled_modules.length}`), value: (r) => (r.enabled_modules === null ? '' : String(r.enabled_modules.length)) },
        { key: 'users', header: t('qa.pf.users'), sortKey: 'users_count', align: 'end', cell: (r) => <span className="ltr-iso tabular-nums">{cap(r.users_count, r.max_users)}</span>, value: (r) => String(r.users_count) },
        { key: 'branches', header: t('qa.pf.branches'), sortKey: 'branches_count', align: 'end', cell: (r) => <span className="ltr-iso tabular-nums">{cap(r.branches_count, r.max_branches)}</span>, value: (r) => String(r.branches_count) },
        { key: 'created', header: t('qa.pf.created'), sortKey: 'created_at', show: 'xl', cell: (r) => formatDate(r.created_at), value: (r) => r.created_at },
        { key: 'state', header: t('qa.pf.status'), card: 'badge', cell: (r) => <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? t('qa.pf.active') : t('qa.pf.inactive')}</Badge>, value: (r) => (r.is_active ? t('qa.pf.active') : t('qa.pf.inactive')) },
        {
            key: 'enter', header: '', align: 'end', required: true,
            cell: (r) => (
                <Button size="sm" variant="primary" disabled={!r.is_active} aria-label={t('qa.pf.enterFor', { name: r.name })} icon={<LogIn className="size-4" aria-hidden />} onClick={() => router.post('/platform/acting-company', { company_id: r.id })} data-testid={`enter-${r.slug}`}>
                    {t('qa.pf.enter')}
                </Button>
            ),
            value: () => '',
        },
    ];
    return (
        <PlatformLayout title={t('qa.pf.title')}>
            <div className="mb-5">
                <h1 className="text-xl font-semibold text-ink">{t('qa.pf.title')}</h1>
                <p className="text-[14px] text-ink-2">{t('qa.pf.subtitle')}. {t('qa.pf.audited')}</p>
            </div>
            <DataList<Row>
                id="platform-companies" title={t('qa.pf.nav')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="search" searchPlaceholder={t('qa.pf.search')} emptyTitle={t('qa.pf.empty')} emptyDescription=""
            />
        </PlatformLayout>
    );
}
