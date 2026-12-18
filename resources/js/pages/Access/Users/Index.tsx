import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Checkbox, Input, Select, Sheet, useToast } from '@/components/ui';
import { SecretDialog } from '@/components/admin/SecretDialog';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { Paginated } from '@/types/shared';
import type { BranchOption, PlanUsage, UserRow } from '@/types/access';

interface Props { users: Paginated<UserRow>; roles: Array<{ id: string; name: string }>; branches: BranchOption[]; plan: PlanUsage }
const ONLY = ['users', 'filters'];

export default function UsersIndex({ users, roles, branches, plan }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const list = useInertiaList({ only: ONLY, defaults: useMemo(() => ({ sort: 'name' }), []) });
    const [creating, setCreating] = useState(false);
    const [secret, setSecret] = useState<string | null>(null);
    const full = plan.users.max !== null && plan.users.used >= plan.users.max;
    const filters: FilterDef[] = [
        { key: 'role', type: 'select', label: t('ad.acc.role'), options: roles.map((r) => ({ value: r.name, label: r.name })) },
        { key: 'branch', type: 'select', label: t('ad.f.branch'), options: branches.map((b) => ({ value: b.id, label: b.name })) },
        { key: 'is_active', type: 'select', label: t('ad.status'), options: [{ value: '1', label: t('ad.active') }, { value: '0', label: t('ad.inactive') }] },
    ];
    const columns: DataListColumn<UserRow>[] = [
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (u) => <span className="font-medium">{u.name}</span>, value: (u) => u.name },
        { key: 'email', header: t('ad.acc.email'), sortKey: 'email', card: 'subtitle', cell: (u) => u.email, value: (u) => u.email },
        { key: 'roles', header: t('ad.acc.roles'), cell: (u) => u.roles.join(', '), value: (u) => u.roles.join(', ') },
        { key: 'branches', header: t('ad.acc.branches'), show: 'lg', cell: (u) => u.branches.map((b) => b.code ?? b.name).join(', '), value: (u) => u.branches.map((b) => b.name).join(', ') },
        { key: 'seen', header: t('ad.acc.lastLogin'), sortKey: 'last_login_at', show: 'xl', cell: (u) => (u.last_login_at ? formatDate(u.last_login_at, true) : t('ad.ins.never')), value: (u) => u.last_login_at ?? '' },
        { key: '2fa', header: '2FA', show: 'xl', cell: (u) => (u.two_factor_enabled ? t('ad.on') : t('ad.off')), value: (u) => (u.two_factor_enabled ? 'on' : 'off') },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (u) => (u.is_active ? <Badge tone={u.must_change_password ? 'warning' : 'success'}>{u.must_change_password ? t('ad.acc.pending') : t('ad.active')}</Badge> : <Badge>{t('ad.inactive')}</Badge>), value: (u) => (u.is_active ? 'active' : 'inactive') },
    ];
    return (
        <AppLayout title={t('ad.settings.i.users')} wide>
            <p className="mb-3 text-[13px] text-ink-3" data-testid="plan-usage">{t('ad.acc.planUsers', { used: plan.users.used, max: plan.users.max ?? t('ad.acc.unlimited') })}</p>
            <DataList<UserRow> id="users" title={t('ad.settings.i.users')} list={list} rows={users.data} meta={users} rowKey={(u) => u.id} filters={filters} columns={columns} searchKey="search"
                rowHref={(u) => `/access/users/${u.id}`} emptyTitle={t('ad.acc.noUsers')}
                toolbar={can('users.create') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} disabled={full} title={full ? t('ad.acc.planFull') : undefined} onClick={() => setCreating(true)} data-testid="user-new">{t('ad.new', { what: t('ad.acc.user') })}</Button> : null} />
            {creating ? <NewUser roles={roles} branches={branches} onClose={() => setCreating(false)} onCreated={(pw) => { setCreating(false); setSecret(pw); router.reload({ only: ['users', 'plan'] }); }} /> : null}
            {secret ? <SecretDialog title={t('ad.acc.tempTitle')} description={t('ad.acc.tempBody')} secret={secret} onClose={() => setSecret(null)} /> : null}
        </AppLayout>
    );
}

function NewUser({ roles, branches, onClose, onCreated }: { roles: Array<{ id: string; name: string }>; branches: BranchOption[]; onClose: () => void; onCreated: (tempPassword: string) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ name: '', email: '', phone: '', discount_limit_percent: '', cash_shift_rule: 'optional' });
    const [roleIds, setRoleIds] = useState<string[]>([]);
    const [branchIds, setBranchIds] = useState<string[]>(branches.length === 1 ? [branches[0]!.id] : []);
    const pick = (list: string[], set: (v: string[]) => void, id: string, on: boolean) => set(on ? [...list, id] : list.filter((x) => x !== id));
    const save = async () => {
        try {
            const r = await form.submit<{ data: { temp_password: string } }>('POST', '/access/users', {
                phone: form.data.phone || null, discount_limit_percent: form.data.discount_limit_percent === '' ? null : form.data.discount_limit_percent,
                role_ids: roleIds, branch_ids: branchIds, default_branch_id: branchIds[0] ?? null,
            });
            toast.success(t('ad.saved'));
            onCreated(r.data.temp_password);
        } catch { /* shown in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.new', { what: t('ad.acc.user') })} placement="right" footer={<Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="user-save">{t('ad.save')}</Button>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError} />
                <Input label={t('ad.f.name')} value={String(form.data.name)} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required />
                <Input label={t('ad.acc.email')} type="email" value={String(form.data.email)} onChange={(e) => form.set('email', e.target.value)} error={form.errors.email} required />
                <Input label={t('ad.f.phone')} value={String(form.data.phone)} onChange={(e) => form.set('phone', e.target.value)} error={form.errors.phone} />
                <fieldset className="flex flex-col gap-1.5"><legend className="mb-1 text-sm font-medium text-ink">{t('ad.acc.roles')}</legend>
                    {roles.map((r) => <Checkbox key={r.id} label={r.name} checked={roleIds.includes(r.id)} onChange={(e) => pick(roleIds, setRoleIds, r.id, e.target.checked)} />)}
                    {form.errors.role_ids ? <p role="alert" className="text-xs text-danger">{form.errors.role_ids}</p> : null}
                </fieldset>
                {branches.length > 1 ? (
                    <fieldset className="flex flex-col gap-1.5"><legend className="mb-1 text-sm font-medium text-ink">{t('ad.acc.branches')}</legend>
                        {branches.map((b) => <Checkbox key={b.id} label={b.name} checked={branchIds.includes(b.id)} onChange={(e) => pick(branchIds, setBranchIds, b.id, e.target.checked)} />)}
                        {form.errors.branch_ids ? <p role="alert" className="text-xs text-danger">{form.errors.branch_ids}</p> : null}
                    </fieldset>
                ) : null}
                <details><summary className="cursor-pointer text-sm font-medium text-accent">{t('ad.more')}</summary>
                    <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <Input label={t('ad.acc.discountLimit')} type="number" min={0} max={100} step="0.5" value={String(form.data.discount_limit_percent)} onChange={(e) => form.set('discount_limit_percent', e.target.value)} error={form.errors.discount_limit_percent} hint={t('ad.acc.discountHint')} />
                        <Select label={t('ad.acc.cashRule')} value={String(form.data.cash_shift_rule)} onChange={(e) => form.set('cash_shift_rule', e.target.value)} options={['none', 'optional', 'required'].map((v) => ({ value: v, label: t(`ad.acc.cash.${v}` as MessageKey) }))} hint={t('ad.acc.cashHint')} />
                    </div>
                </details>
            </div>
        </Sheet>
    );
}
