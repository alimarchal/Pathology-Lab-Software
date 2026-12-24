import { useMemo, useState, type FormEvent } from 'react';
import { router } from '@inertiajs/react';
import { Ban, CheckCircle2, KeyRound, Pencil, Plus } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useApiForm } from '@/components/form';
import { Avatar, Badge, Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { SecretDialog } from '@/components/admin/SecretDialog';
import { useUserActions } from '@/components/admin/useUserActions';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { Paginated } from '@/types/shared';
import type { BranchOption, PlanUsage, UserRow } from '@/types/access';

interface Props { users: Paginated<UserRow>; roles: Array<{ id: string; name: string }>; branches: BranchOption[]; plan: PlanUsage }
const ONLY = ['users', 'filters'];
const DEFAULTS = { sort: 'name' };

export default function UsersIndex({ users, roles, branches, plan }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [creating, setCreating] = useState(false);
    const [secret, setSecret] = useState<string | null>(null);
    const refresh = () => router.reload({ only: ['users', 'plan'] });
    const actions = useUserActions({ onSecret: setSecret, onDone: refresh });
    const full = plan.users.max !== null && plan.users.used >= plan.users.max;
    const filters: FilterDef[] = [
        { key: 'is_active', type: 'select', label: t('ad.status'), options: [{ value: '1', label: t('ad.active') }, { value: '0', label: t('ad.inactive') }] },
        { key: 'role', type: 'select', label: t('us.role'), options: roles.map((r) => ({ value: r.name, label: r.name })) },
        { key: 'branch', type: 'select', label: t('ad.f.branch'), options: branches.map((b) => ({ value: b.id, label: b.name })) },
    ];
    const columns: DataListColumn<UserRow>[] = [
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (u) => <span className="flex items-center gap-3 py-1"><Avatar name={u.name} /><span className="font-medium">{u.name}</span></span>, value: (u) => u.name },
        { key: 'email', header: t('ad.acc.email'), sortKey: 'email', card: 'subtitle', cell: (u) => <span className="ltr-iso">{u.email}</span>, value: (u) => u.email },
        { key: 'roles', header: t('ad.acc.roles'), cell: (u) => <span className="flex flex-wrap gap-1">{u.roles.map((r) => <Badge key={r} tone="accent">{r}</Badge>)}</span>, value: (u) => u.roles.join(', ') },
        { key: 'branches', header: t('ad.acc.branches'), show: 'lg', cell: (u) => <span className="flex flex-wrap gap-1">{u.branches.map((b) => <Badge key={b.id}>{b.code ?? b.name}</Badge>)}</span>, value: (u) => u.branches.map((b) => b.name).join(', ') },
        { key: 'seen', header: t('ad.acc.lastLogin'), sortKey: 'last_login_at', show: 'lg', cell: (u) => (u.last_login_at ? formatDate(u.last_login_at, true) : <span className="text-ink-3">{t('ad.ins.never')}</span>), value: (u) => u.last_login_at ?? '' },
        { key: '2fa', header: '2FA', defaultHidden: true, cell: (u) => (u.two_factor_enabled ? t('ad.on') : t('ad.off')), value: (u) => (u.two_factor_enabled ? t('ad.on') : t('ad.off')) },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (u) => (u.is_active ? <Badge dot tone={u.must_change_password ? 'warning' : 'success'}>{u.must_change_password ? t('ad.acc.pending') : t('ad.active')}</Badge> : <Badge dot>{t('ad.inactive')}</Badge>), value: (u) => (u.is_active ? t('ad.active') : t('ad.inactive')) },
    ];
    return (
        <SettingsLayout wide
            title={t('ad.settings.i.users')}
            subtitle={<span data-testid="plan-usage">{plan.users.max === null ? t('us.count', { n: plan.users.used }) : t('ad.acc.planUsers', { used: plan.users.used, max: plan.users.max })}</span>}
            actions={can('users.create') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} disabled={full} title={full ? t('ad.acc.planFull') : undefined} onClick={() => setCreating(true)} data-testid="user-new">{t('us.new')}</Button> : undefined}
        >
            <DataList<UserRow>
                id="users" title={t('ad.settings.i.users')} list={list} rows={users.data} meta={users} rowKey={(u) => u.id} filters={filters} columns={columns}
                searchKey="search" searchPlaceholder={t('us.search')} quickKey="is_active" rowHref={(u) => `/access/users/${u.id}`} emptyTitle={t('ad.acc.noUsers')}
                rowActions={(u) => [
                    { key: 'open', label: can('users.update') ? t('ad.edit') : t('us.open'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, href: `/access/users/${u.id}` },
                    { key: 'reset', label: t('ad.acc.reset'), icon: <KeyRound className="size-4 text-ink-3" aria-hidden />, onClick: () => void actions.reset(u), hidden: !can('users.update') },
                    { key: 'active', label: u.is_active ? t('ad.acc.deactivate') : t('ad.acc.activate'), icon: u.is_active ? <Ban className="size-4" aria-hidden /> : <CheckCircle2 className="size-4 text-ink-3" aria-hidden />, danger: u.is_active, onClick: () => void actions.toggleActive(u), hidden: !can('users.delete') },
                ]}
            />
            {creating ? <NewUser roles={roles} branches={branches} onClose={() => setCreating(false)} onCreated={(pw) => { setCreating(false); setSecret(pw); refresh(); }} /> : null}
            {secret ? <SecretDialog title={t('ad.acc.tempTitle')} description={t('ad.acc.tempBody')} secret={secret} onClose={() => setSecret(null)} /> : null}
        </SettingsLayout>
    );
}

/** Name, email, role, branch. More roles or branches are added on the user's own page. */
function NewUser({ roles, branches, onClose, onCreated }: { roles: Props['roles']; branches: BranchOption[]; onClose: () => void; onCreated: (tempPassword: string) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ name: '', email: '', phone: '', discount_limit_percent: '', cash_shift_rule: 'optional' });
    const [role, setRole] = useState('');
    const [branch, setBranch] = useState(branches.length === 1 ? (branches[0]?.id ?? '') : '');
    const s = (k: string) => String(form.data[k] ?? '');
    const roleOptions = useMemo(() => [{ value: '', label: t('us.pickRole') }, ...roles.map((r) => ({ value: r.id, label: r.name }))], [roles, t]);
    const save = async (e?: FormEvent) => {
        e?.preventDefault();
        try {
            const r = await form.submit<{ data: { temp_password: string } }>('POST', '/access/users', {
                phone: form.data.phone || null, discount_limit_percent: form.data.discount_limit_percent === '' ? null : form.data.discount_limit_percent,
                role_ids: role ? [role] : [], branch_ids: branch ? [branch] : [], default_branch_id: branch || null,
            });
            toast.success(t('ad.saved'));
            onCreated(r.data.temp_password);
        } catch { /* shown in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={t('us.new')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="user-save">{t('ad.save')}</Button></>}>
            <form onSubmit={(e) => void save(e)} className="flex flex-col gap-4" noValidate>
                <FormAlert message={form.formError} />
                <Input label={t('ad.f.name')} value={s('name')} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required data-autofocus />
                <Input label={t('ad.acc.email')} type="email" dir="ltr" value={s('email')} onChange={(e) => form.set('email', e.target.value)} error={form.errors.email} required />
                <Select label={t('us.role')} value={role} onChange={(e) => setRole(e.target.value)} options={roleOptions} error={form.errors.role_ids} required data-testid="user-role" />
                {branches.length > 1 ? <Select label={t('ad.f.branch')} value={branch} onChange={(e) => setBranch(e.target.value)} options={[{ value: '', label: t('us.pickBranch') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} error={form.errors.branch_ids} required /> : null}
                <details><summary className="cursor-pointer text-[13px] font-medium text-accent">{t('ad.more')}</summary>
                    <div className="mt-3 flex flex-col gap-4">
                        <Input label={t('ad.f.phone')} dir="ltr" value={s('phone')} onChange={(e) => form.set('phone', e.target.value)} error={form.errors.phone} />
                        <Input label={t('ad.acc.discountLimit')} type="number" min={0} max={100} step="0.5" value={s('discount_limit_percent')} onChange={(e) => form.set('discount_limit_percent', e.target.value)} error={form.errors.discount_limit_percent} hint={t('us.discountShort')} />
                        <Select label={t('ad.acc.cashRule')} value={s('cash_shift_rule')} onChange={(e) => form.set('cash_shift_rule', e.target.value)} options={['none', 'optional', 'required'].map((v) => ({ value: v, label: t(`ad.acc.cash.${v}` as MessageKey) }))} hint={t('us.cashShort')} />
                    </div>
                </details>
                <button type="submit" hidden />
            </form>
        </Sheet>
    );
}
