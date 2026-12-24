import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { Ban, CheckCircle2, KeyRound } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert } from '@/components/form';
import { Avatar, Badge, Button, Checkbox, Input, SettingRow, SettingsGroup, Sheet, Tabs, controlClass, useToast, SelectBox } from '@/components/ui';
import { StickyBar, useUnsavedGuard } from '@/components/admin/kit';
import { SecretDialog } from '@/components/admin/SecretDialog';
import { UserPermissions } from '@/components/admin/UserPermissions';
import { useUserActions } from '@/components/admin/useUserActions';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { BranchOption, MatrixGroup, UserOverrides, UserRow } from '@/types/access';

type User = UserRow & { role_ids: string[] };
interface Props { user: User; overrides: UserOverrides; effective: MatrixGroup[]; branches: BranchOption[] }
interface RoleOpt { id: string; name: string }
type TabKey = 'account' | 'permissions';

/** One person: account (profile, roles, branches) and, behind a tab, what they can do and why. */
export default function UserShow({ user, overrides, effective, branches }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<TabKey>(() => (new URLSearchParams(window.location.search).get('tab') === 'permissions' ? 'permissions' : 'account'));
    const [secret, setSecret] = useState<string | null>(null);
    const reload = () => router.reload();
    const actions = useUserActions({ onSecret: setSecret, onDone: reload });
    const canAssign = can('users.assign_roles');
    // fresh values from the server ("5" comes back as "5.00") start a fresh form
    const accountKey = JSON.stringify([user.name, user.email, user.phone, user.discount_limit_percent, user.cash_shift_rule, user.role_ids, user.branches, user.default_branch_id]);
    const allowed = effective.reduce((n, g) => n + g.permissions.filter((p) => p.allowed).length, 0);

    return (
        <AppLayout
            title={user.name}
            subtitle={
                <span className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <Badge dot tone={user.is_active ? 'success' : 'neutral'}>{user.is_active ? t('ad.active') : t('ad.inactive')}</Badge>
                    {user.must_change_password ? <Badge tone="warning">{t('ad.acc.pending')}</Badge> : null}
                    <span className="ltr-iso">{user.email}</span>
                    <span>{user.last_login_at ? t('ad.acc.lastSeenAt', { when: formatDate(user.last_login_at, true) }) : t('ad.acc.neverSignedIn')}</span>
                    <span>2FA {user.two_factor_enabled ? t('ad.on') : t('ad.off')}</span>
                </span>
            }
            actions={
                <>
                    {can('users.update') ? <Button icon={<KeyRound className="size-4" aria-hidden />} onClick={() => void actions.reset(user)} data-testid="user-reset">{t('ad.acc.reset')}</Button> : null}
                    {can('users.delete') ? (
                        <Button variant="ghost" className={user.is_active ? 'text-danger hover:text-danger' : undefined} icon={user.is_active ? <Ban className="size-4" aria-hidden /> : <CheckCircle2 className="size-4" aria-hidden />} onClick={() => void actions.toggleActive(user)}>
                            {user.is_active ? t('ad.acc.deactivate') : t('ad.acc.activate')}
                        </Button>
                    ) : null}
                </>
            }
        >
            <div className="flex flex-col gap-5">
                <div className="min-w-0 max-w-full [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs<TabKey> value={tab} onChange={setTab} items={[{ key: 'account', label: t('us.tab.account') }, { key: 'permissions', label: t('us.tab.permissions'), count: allowed }]} /></div>
                {/* both stay mounted, so unsaved edits survive a look at the other tab */}
                <div hidden={tab !== 'account'}><Account key={accountKey} user={user} branches={branches} canEdit={can('users.update')} canAssign={canAssign} onSaved={reload} /></div>
                <div hidden={tab !== 'permissions'}><UserPermissions key={JSON.stringify(overrides)} user={user} overrides={overrides} effective={effective} canAssign={canAssign} onSaved={reload} /></div>
            </div>
            {secret ? <SecretDialog title={t('ad.acc.tempTitle')} description={t('ad.acc.tempBody')} secret={secret} onClose={() => setSecret(null)} /> : null}
        </AppLayout>
    );
}

const same = (a: ReadonlyArray<string>, b: ReadonlyArray<string>): boolean => a.length === b.length && a.every((x) => b.includes(x));

/** Profile, limits, roles and branches with ONE save. A change of roles or branches is confirmed first. */
function Account({ user, branches, canEdit, canAssign, onSaved }: { user: User; branches: BranchOption[]; canEdit: boolean; canAssign: boolean; onSaved: () => void }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const initial = { name: user.name, email: user.email, phone: user.phone ?? '', discount_limit_percent: user.discount_limit_percent === null ? '' : String(user.discount_limit_percent), cash_shift_rule: user.cash_shift_rule ?? 'optional' };
    const oldBranches = user.branches.map((b) => b.id);
    const oldDefault = user.default_branch_id ?? oldBranches[0] ?? '';
    const [f, setF] = useState<Record<keyof typeof initial, string>>(initial);
    const [roles, setRoles] = useState<RoleOpt[]>([]);
    const [roleIds, setRoleIds] = useState<string[]>(user.role_ids);
    const [branchIds, setBranchIds] = useState<string[]>(oldBranches);
    const [def, setDef] = useState(oldDefault);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [confirming, setConfirming] = useState(false);

    // role options need roles.view; without it the current names are shown
    const seesRoles = can('roles.view');
    useEffect(() => { if (seesRoles) api.get<{ roles: RoleOpt[] }>('/access/roles').then((r) => setRoles(r.roles)).catch(() => setRoles([])); }, [seesRoles]);

    const keys = Object.keys(initial) as Array<keyof typeof initial>;
    const profileDirty = keys.some((k) => f[k] !== initial[k]);
    const rolesDirty = !same(roleIds, user.role_ids);
    const branchesDirty = !same(branchIds, oldBranches) || def !== oldDefault;
    const accessDirty = rolesDirty || !same(branchIds, oldBranches);
    const dirty = profileDirty || rolesDirty || branchesDirty;
    useUnsavedGuard(dirty);

    const set = (k: keyof typeof f, v: string) => setF((x) => ({ ...x, [k]: v }));
    const toggle = (ids: string[], id: string, on: boolean) => (on ? [...ids, id] : ids.filter((x) => x !== id));
    const discard = () => { setF(initial); setRoleIds(user.role_ids); setBranchIds(oldBranches); setDef(oldDefault); setErrors({}); setErr(null); };

    const save = async () => {
        setBusy(true); setErr(null); setErrors({});
        try {
            if (profileDirty) await api.patch(`/access/users/${user.id}`, { ...f, phone: f.phone || null, discount_limit_percent: f.discount_limit_percent === '' ? null : f.discount_limit_percent });
            if (rolesDirty) await api.put(`/access/users/${user.id}/roles`, { role_ids: roleIds });
            if (branchesDirty) await api.put(`/access/users/${user.id}/branches`, { branch_ids: branchIds, default_branch_id: branchIds.includes(def) ? def : (branchIds[0] ?? null) });
            toast.success(t('ad.saved'));
            onSaved();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422 && keys.some((k) => e.errors[k])) setErrors(e.firstErrors);
            else setErr(e instanceof Error ? e.message : t('common.error'));
        } finally { setBusy(false); setConfirming(false); }
    };

    const roleName = (id: string) => roles.find((r) => r.id === id)?.name ?? id;
    const branchName = (id: string) => branches.find((b) => b.id === id)?.name ?? id;
    const changes = [
        ...roleIds.filter((id) => !user.role_ids.includes(id)).map((id) => ({ add: true, what: t('us.role'), name: roleName(id) })),
        ...user.role_ids.filter((id) => !roleIds.includes(id)).map((id) => ({ add: false, what: t('us.role'), name: roleName(id) })),
        ...branchIds.filter((id) => !oldBranches.includes(id)).map((id) => ({ add: true, what: t('ad.f.branch'), name: branchName(id) })),
        ...oldBranches.filter((id) => !branchIds.includes(id)).map((id) => ({ add: false, what: t('ad.f.branch'), name: branchName(id) })),
    ];
    const missing = roleIds.length === 0 || branchIds.length === 0;

    return (
        <div className="flex flex-col gap-6">
            <FormAlert message={err} />
            <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-2">
                <SettingsGroup title={t('ad.acc.details')}>
                    <div className="flex items-start gap-4 px-4 py-4 sm:px-5">
                        <Avatar name={user.name} size="lg" className="max-sm:hidden" />
                        <div className="grid min-w-0 flex-1 grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="sm:col-span-2"><Input label={t('ad.f.name')} value={f.name} disabled={!canEdit} onChange={(e) => set('name', e.target.value)} error={errors.name} /></div>
                            <Input label={t('ad.acc.email')} type="email" dir="ltr" value={f.email} disabled={!canEdit} onChange={(e) => set('email', e.target.value)} error={errors.email} />
                            <Input label={t('ad.f.phone')} dir="ltr" value={f.phone} disabled={!canEdit} onChange={(e) => set('phone', e.target.value)} error={errors.phone} />
                        </div>
                    </div>
                </SettingsGroup>

                <SettingsGroup title={t('us.limits')}>
                    <SettingRow label={t('ad.acc.discountLimit')} help={t('us.discountShort')} error={errors.discount_limit_percent}>
                        <input aria-label={t('ad.acc.discountLimit')} className={controlClass} type="number" min={0} max={100} step="0.5" value={f.discount_limit_percent} disabled={!canEdit} onChange={(e) => set('discount_limit_percent', e.target.value)} />
                    </SettingRow>
                    <SettingRow label={t('ad.acc.cashRule')} help={t('us.cashShort')} error={errors.cash_shift_rule}>
                        <SelectBox aria-label={t('ad.acc.cashRule')} className={controlClass} value={f.cash_shift_rule} disabled={!canEdit} onChange={(e) => set('cash_shift_rule', e.target.value)}>
                            {(['none', 'optional', 'required'] as const).map((v) => <option key={v} value={v}>{t(`ad.acc.cash.${v}` as MessageKey)}</option>)}
                        </SelectBox>
                    </SettingRow>
                </SettingsGroup>

                <SettingsGroup title={t('ad.acc.roles')}>
                    <div className="grid grid-cols-1 gap-x-6 gap-y-2 px-4 py-4 sm:grid-cols-2 sm:px-5" role="group" aria-label={t('ad.acc.roles')}>
                        {roles.length === 0 ? <p className="text-sm text-ink">{user.roles.join(', ')}</p> : roles.filter((r) => (r.name !== 'Patient' && r.name !== 'Referring Doctor') || user.role_ids.includes(r.id)).map((r) => <Checkbox key={r.id} label={r.name} checked={roleIds.includes(r.id)} disabled={!canAssign} onChange={(e) => setRoleIds(toggle(roleIds, r.id, e.target.checked))} />)}
                    </div>
                </SettingsGroup>

                <SettingsGroup title={t('ad.acc.branches')}>
                    <div className="grid grid-cols-1 gap-x-6 gap-y-2 px-4 py-4 sm:grid-cols-2 sm:px-5" role="group" aria-label={t('ad.acc.branches')}>
                        {branches.map((b) => <Checkbox key={b.id} label={b.name} checked={branchIds.includes(b.id)} disabled={!canAssign} onChange={(e) => setBranchIds(toggle(branchIds, b.id, e.target.checked))} />)}
                    </div>
                    {branchIds.length > 1 ? (
                        <SettingRow label={t('ad.acc.defaultBranch')}>
                            <SelectBox aria-label={t('ad.acc.defaultBranch')} className={controlClass} value={branchIds.includes(def) ? def : (branchIds[0] ?? '')} disabled={!canAssign} onChange={(e) => setDef(e.target.value)}>
                                {branches.filter((b) => branchIds.includes(b.id)).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                            </SelectBox>
                        </SettingRow>
                    ) : null}
                </SettingsGroup>
            </div>

            {dirty ? (
                <StickyBar note={missing ? <span className="text-danger">{t('us.keepOne')}</span> : t('us.unsaved')}>
                    <Button onClick={discard}>{t('ro.discard')}</Button>
                    <Button variant="primary" disabled={missing} loading={busy && !confirming} onClick={() => (accessDirty ? setConfirming(true) : void save())} data-testid="user-save-all">{t('ad.save')}</Button>
                </StickyBar>
            ) : null}

            <Sheet open={confirming} onClose={() => setConfirming(false)} title={t('um.accessConfirm', { name: user.name })}
                footer={<><Button onClick={() => setConfirming(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="user-access-confirm">{t('ad.save')}</Button></>}>
                <ul className="flex flex-col gap-2 text-[14px]">
                    {changes.map((c) => <li key={`${c.add}${c.what}${c.name}`} className={c.add ? 'text-success' : 'text-danger'}>{c.add ? '+' : '−'} {c.what}: {c.name}</li>)}
                </ul>
            </Sheet>
        </div>
    );
}
