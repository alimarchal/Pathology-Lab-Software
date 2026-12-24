import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Copy, Lock, Pencil, Plus } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { RoleSheet, type Landing } from '@/components/admin/RoleSheet';
import { Badge, Button } from '@/components/ui';
import { useLocalList } from '@/lib/admin/localList';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { RoleRow } from '@/types/access';

/** Portal logins get these by themselves; they are not staff roles. */
const PORTAL_ROLES = ['Patient', 'Referring Doctor'];
const SORTERS = { name: (r: RoleRow) => r.name, users: (r: RoleRow) => r.users_count, permissions: (r: RoleRow) => r.permissions.length };
const match = (r: RoleRow, f: Record<string, string>) => !PORTAL_ROLES.includes(r.name) && `${r.name} ${r.description ?? ''}`.toLocaleLowerCase().includes((f.q ?? '').trim().toLocaleLowerCase());

export default function RolesIndex({ roles = [], landings }: { roles?: RoleRow[]; landings: Landing[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const manage = can('roles.manage');
    const [creating, setCreating] = useState<RoleRow | 'blank' | null>(null);
    const { list, rows } = useLocalList(roles, { sort: 'name', match, sorters: SORTERS });
    const filters: FilterDef[] = [{ key: 'q', type: 'text', label: t('ro.search') }];
    const columns: DataListColumn<RoleRow>[] = [
        {
            key: 'name', header: t('us.role'), sortKey: 'name', required: true, card: 'title', value: (r) => r.name,
            cell: (r) => <span className="flex flex-wrap items-center gap-2 py-1"><span className="font-medium">{r.name}</span>{r.locked ? <Badge><Lock className="size-3" aria-hidden />{t('ad.acc.locked')}</Badge> : null}</span>,
        },
        { key: 'description', header: t('ad.f.description'), show: 'lg', card: 'subtitle', cell: (r) => <span className="line-clamp-1 text-ink-3">{r.description ?? ''}</span>, value: (r) => r.description ?? '' },
        { key: 'users', header: t('ro.people'), sortKey: 'users', align: 'end', cell: (r) => <span className="tabular-nums">{r.users_count}</span>, value: (r) => r.users_count },
        { key: 'permissions', header: t('ad.acc.permissions'), sortKey: 'permissions', align: 'end', cell: (r) => <span className="tabular-nums">{r.permissions.length}</span>, value: (r) => r.permissions.length },
    ];
    const described = roles.some((r) => r.description);
    return (
        <SettingsLayout wide
            title={t('ad.settings.i.roles')}
            actions={manage ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCreating('blank')} data-testid="role-new">{t('ro.new')}</Button> : undefined}
        >
            <DataList<RoleRow>
                id="roles" title={t('ad.settings.i.roles')} list={list} rows={rows} meta={null} rowKey={(r) => r.id} filters={filters} columns={described ? columns : columns.filter((c) => c.key !== 'description')}
                searchKey="q" searchPlaceholder={t('ro.search')} rowHref={(r) => `/access/roles/${r.id}`} emptyTitle={t('ro.none')}
                rowActions={(r) => [
                    { key: 'open', label: r.locked || !manage ? t('us.open') : t('ad.edit'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, href: `/access/roles/${r.id}` },
                    { key: 'copy', label: t('ro.copy'), icon: <Copy className="size-4 text-ink-3" aria-hidden />, onClick: () => setCreating(r), hidden: !manage },
                ]}
            />
            {creating ? <RoleSheet base={creating === 'blank' ? null : creating} landings={landings} onClose={() => setCreating(null)} onSaved={(id) => router.visit(id ? `/access/roles/${id}` : '/access/roles')} /> : null}
        </SettingsLayout>
    );
}
