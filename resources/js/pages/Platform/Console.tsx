import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Ban, ClipboardList, LogIn, MoreHorizontal, Plus, RotateCcw, SlidersHorizontal } from 'lucide-react';
import PlatformLayout from '@/layouts/PlatformLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { PlanSheet, SuspendSheet, type CompanyRow } from '@/components/platform/CompanyDialogs';
import { SecretDialog } from '@/components/admin/SecretDialog';
import { Badge, Button, MenuItem, Popover } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

type Row = CompanyRow;

interface Created {
    id: string;
    name: string;
    owner_email: string;
    temp_password: string;
    branch: string;
}

export default function Console({ modules = [], created = null }: { modules?: string[]; created?: Created | null }) {
    const { t } = useI18n();
    const [plan, setPlan] = useState<Row | null>(null);
    const [suspend, setSuspend] = useState<Row | null>(null);
    const [secret, setSecret] = useState<Created | null>(created);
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
        {
            key: 'state', header: t('qa.pf.status'), card: 'badge',
            cell: (r) => <Badge tone={r.is_active ? 'success' : r.suspended_at ? 'danger' : 'neutral'}>{r.is_active ? t('qa.pf.active') : r.suspended_at ? t('pt.suspended') : t('qa.pf.inactive')}</Badge>,
            value: (r) => (r.is_active ? t('qa.pf.active') : t('qa.pf.inactive')),
        },
        {
            key: 'enter', header: '', align: 'end', required: true,
            cell: (r) => (
                <div className="flex flex-wrap items-center justify-start gap-1.5 md:justify-end">
                    <Button size="sm" variant="primary" className="shrink-0 whitespace-nowrap" disabled={!r.is_active} aria-label={t('qa.pf.enterFor', { name: r.name })} icon={<LogIn className="size-4" aria-hidden />} onClick={() => router.post('/platform/acting-company', { company_id: r.id })} data-testid={`enter-${r.slug}`}>
                        {t('qa.pf.enter')}
                    </Button>
                    <Popover
                        label={t('pt.manage', { name: r.name })} role="menu" align="end" panelClassName="w-52"
                        trigger={(p) => <Button {...p} size="sm" aria-label={t('pt.manage', { name: r.name })} data-testid={`manage-${r.slug}`} icon={<MoreHorizontal className="size-4" aria-hidden />} />}
                    >
                        {({ close }) => (
                            <div className="flex flex-col">
                                <MenuItem icon={<SlidersHorizontal className="size-4" aria-hidden />} onClick={() => { close(); setPlan(r); }} data-testid={`plan-${r.slug}`}>{t('pt.editPlan')}</MenuItem>
                                <MenuItem icon={<ClipboardList className="size-4" aria-hidden />} disabled={!r.is_active} onClick={() => { close(); router.post('/platform/acting-company', { company_id: r.id, then: 'audit' }); }} data-testid={`audit-${r.slug}`}>{t('pt.openAudit')}</MenuItem>
                                <MenuItem icon={r.is_active ? <Ban className="size-4" aria-hidden /> : <RotateCcw className="size-4" aria-hidden />} onClick={() => { close(); setSuspend(r); }} data-testid={`suspend-${r.slug}`}>{r.is_active ? t('pt.suspend.menu') : t('pt.react.menu')}</MenuItem>
                            </div>
                        )}
                    </Popover>
                </div>
            ),
            value: () => '',
        },
    ];
    return (
        <PlatformLayout title={t('qa.pf.title')}>
            <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-xl font-semibold text-ink">{t('qa.pf.title')}</h1>
                    <p className="text-[14px] text-ink-2">{t('qa.pf.subtitle')}. {t('qa.pf.audited')}</p>
                </div>
                <Link href="/platform/companies/create" data-testid="new-company" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white shadow-sm hover:brightness-110">
                    <Plus className="size-4" aria-hidden />{t('pt.newCompany')}
                </Link>
            </div>
            <DataList<Row>
                id="platform-companies" title={t('qa.pf.nav')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="search" searchPlaceholder={t('qa.pf.search')} emptyTitle={t('qa.pf.empty')} emptyDescription=""
            />
            <PlanSheet company={plan} modules={modules} onClose={() => setPlan(null)} onSaved={() => list.reload()} />
            <SuspendSheet company={suspend} onClose={() => setSuspend(null)} onDone={() => list.reload()} />
            {secret ? (
                <SecretDialog
                    title={t('pt.created.title', { name: secret.name })}
                    description={t('pt.created.intro', { email: secret.owner_email })}
                    secret={secret.temp_password}
                    onClose={() => setSecret(null)}
                />
            ) : null}
        </PlatformLayout>
    );
}
