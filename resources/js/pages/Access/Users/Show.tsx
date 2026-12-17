import { useEffect, useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Ban, CheckCircle2, KeyRound, ShieldOff } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Checkbox, Input, Select, useToast } from '@/components/ui';
import { Section, StickyBar } from '@/components/admin/kit';
import { SecretDialog } from '@/components/admin/SecretDialog';
import { humanise } from '@/components/admin/PermissionChecklist';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { BranchOption, CatalogueGroup, MatrixGroup, PlanUsage, UserRow } from '@/types/access';

interface Props {
    user: UserRow & { role_ids: string[] };
    overrides: { grants: string[]; denies: Array<{ permission: string; reason: string | null }> };
    effective: MatrixGroup[];
    catalogue: CatalogueGroup[];
    branches: BranchOption[];
    plan: PlanUsage;
}
interface RoleOpt { id: string; name: string }
type Mode = 'default' | 'grant' | 'deny';

export default function UserShow({ user, overrides, effective, branches }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const [secret, setSecret] = useState<string | null>(null);
    const [roles, setRoles] = useState<RoleOpt[] | null>(null);
    const canEdit = can('users.update');
    const canAssign = can('users.assign_roles');

    // role options come from the roles endpoint (permission roles.view); users without it see the current names only
    useEffect(() => { if (can('roles.view')) api.get<{ roles: RoleOpt[] }>('/access/roles').then((r) => setRoles(r.roles)).catch(() => setRoles([])); else setRoles([]); }, []); // eslint-disable-line react-hooks/exhaustive-deps
    const reload = () => router.reload();

    const act = async (fn: () => Promise<unknown>, ok?: string) => {
        try { await fn(); if (ok) toast.success(ok); reload(); } catch (e) { toast.error(e instanceof HttpError ? e.message : t('common.error')); }
    };
    const reset = async () => {
        const r = await confirm({ title: t('ad.acc.resetTitle'), description: t('ad.acc.resetBody'), confirmLabel: t('ad.acc.reset'), danger: true });
        if (!r.confirmed) return;
        try { const res = await api.post<{ data: { temp_password: string } }>(`/access/users/${user.id}/reset-password`); setSecret(res.data.temp_password); } catch (e) { toast.error(e instanceof HttpError ? e.message : t('common.error')); }
    };
    const toggleActive = async () => {
        if (user.is_active) { const r = await confirm({ title: t('ad.acc.deactivateTitle'), description: t('ad.acc.deactivateBody'), confirmLabel: t('ad.acc.deactivate'), danger: true }); if (!r.confirmed) return; }
        await act(() => api.post(`/access/users/${user.id}/${user.is_active ? 'deactivate' : 'activate'}`), t('ad.saved'));
    };

    return (
        <AppLayout title={user.name} wide actions={<Link href="/access/users" className="inline-flex h-9 items-center gap-1.5 rounded-[10px] px-3 text-sm text-ink-2 hover:bg-hover"><ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('ad.back')}</Link>}>
            <div className="mx-auto flex max-w-5xl flex-col gap-5">
                <div className="flex flex-wrap items-center gap-2">
                    {user.is_active ? <Badge tone="success">{t('ad.active')}</Badge> : <Badge>{t('ad.inactive')}</Badge>}
                    {user.must_change_password ? <Badge tone="warning">{t('ad.acc.pending')}</Badge> : null}
                    <Badge tone={user.two_factor_enabled ? 'success' : 'neutral'}>2FA {user.two_factor_enabled ? t('ad.on') : t('ad.off')}</Badge>
                    <span className="text-[13px] text-ink-3">{user.last_login_at ? t('ad.acc.lastSeenAt', { when: formatDate(user.last_login_at, true) }) : t('ad.acc.neverSignedIn')}</span>
                    <span className="ms-auto flex flex-wrap gap-2">
                        {canEdit ? <Button icon={<KeyRound className="size-4" aria-hidden />} onClick={() => void reset()} data-testid="user-reset">{t('ad.acc.reset')}</Button> : null}
                        {can('users.delete') ? <Button variant={user.is_active ? 'danger' : 'secondary'} icon={user.is_active ? <Ban className="size-4" aria-hidden /> : <CheckCircle2 className="size-4" aria-hidden />} onClick={() => void toggleActive()}>{user.is_active ? t('ad.acc.deactivate') : t('ad.acc.activate')}</Button> : null}
                    </span>
                </div>
                <Profile user={user} canEdit={canEdit} onSaved={reload} />
                <Access user={user} roles={roles ?? []} roleNames={user.roles} branches={branches} canAssign={canAssign} onSaved={reload} />
                <Permissions user={user} overrides={overrides} effective={effective} canAssign={canAssign} onSaved={reload} />
            </div>
            {secret ? <SecretDialog title={t('ad.acc.tempTitle')} description={t('ad.acc.tempBody')} secret={secret} onClose={() => setSecret(null)} /> : null}
        </AppLayout>
    );
}

function Profile({ user, canEdit, onSaved }: { user: UserRow; canEdit: boolean; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [f, setF] = useState({ name: user.name, email: user.email, phone: user.phone ?? '', discount_limit_percent: user.discount_limit_percent === null ? '' : String(user.discount_limit_percent), cash_shift_rule: user.cash_shift_rule ?? 'optional' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const dirty = f.name !== user.name || f.email !== user.email || f.phone !== (user.phone ?? '') || f.discount_limit_percent !== (user.discount_limit_percent === null ? '' : String(user.discount_limit_percent)) || f.cash_shift_rule !== (user.cash_shift_rule ?? 'optional');
    const save = async () => {
        setBusy(true); setErr(null); setErrors({});
        try { await api.patch(`/access/users/${user.id}`, { ...f, phone: f.phone || null, discount_limit_percent: f.discount_limit_percent === '' ? null : f.discount_limit_percent }); toast.success(t('ad.saved')); onSaved(); } catch (e) { if (e instanceof HttpError && e.status === 422 && Object.keys(e.errors).length) setErrors(e.firstErrors); else setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    const set = (k: keyof typeof f, v: string) => setF((x) => ({ ...x, [k]: v }));
    return (
        <Section title={t('ad.acc.details')}>
            <FormAlert message={err} />
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Input label={t('ad.f.name')} value={f.name} disabled={!canEdit} onChange={(e) => set('name', e.target.value)} error={errors.name} />
                <Input label={t('ad.acc.email')} type="email" value={f.email} disabled={!canEdit} onChange={(e) => set('email', e.target.value)} error={errors.email} />
                <Input label={t('ad.f.phone')} value={f.phone} disabled={!canEdit} onChange={(e) => set('phone', e.target.value)} error={errors.phone} />
                <Input label={t('ad.acc.discountLimit')} type="number" min={0} max={100} step="0.5" value={f.discount_limit_percent} disabled={!canEdit} onChange={(e) => set('discount_limit_percent', e.target.value)} error={errors.discount_limit_percent} hint={t('ad.acc.discountHint')} />
                <Select label={t('ad.acc.cashRule')} value={f.cash_shift_rule} disabled={!canEdit} onChange={(e) => set('cash_shift_rule', e.target.value)} options={['none', 'optional', 'required'].map((v) => ({ value: v, label: t(`ad.acc.cash.${v}` as MessageKey) }))} hint={t('ad.acc.cashHint')} />
            </div>
            {canEdit ? <div className="mt-4 flex justify-end"><Button variant="primary" loading={busy} disabled={!dirty} onClick={() => void save()} data-testid="user-profile-save">{t('ad.save')}</Button></div> : null}
        </Section>
    );
}

function Access({ user, roles, roleNames, branches, canAssign, onSaved }: { user: UserRow & { role_ids: string[] }; roles: RoleOpt[]; roleNames: string[]; branches: BranchOption[]; canAssign: boolean; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [roleIds, setRoleIds] = useState<string[]>(user.role_ids);
    const [branchIds, setBranchIds] = useState<string[]>(user.branches.map((b) => b.id));
    const [def, setDef] = useState<string>(user.default_branch_id ?? user.branches[0]?.id ?? '');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const toggle = (list: string[], set: (v: string[]) => void, id: string, on: boolean) => set(on ? [...list, id] : list.filter((x) => x !== id));
    const save = async () => {
        setBusy(true); setErr(null);
        try {
            if (roles.length) await api.put(`/access/users/${user.id}/roles`, { role_ids: roleIds });
            await api.put(`/access/users/${user.id}/branches`, { branch_ids: branchIds, default_branch_id: branchIds.includes(def) ? def : (branchIds[0] ?? null) });
            toast.success(t('ad.saved')); onSaved();
        } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    return (
        <Section title={t('ad.acc.accessTitle')} hint={t('ad.acc.accessHint')}>
            <FormAlert message={err} />
            <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
                <fieldset className="flex flex-col gap-1.5"><legend className="mb-1 text-sm font-medium text-ink">{t('ad.acc.roles')}</legend>
                    {roles.length === 0 ? <p className="text-sm text-ink-2">{roleNames.join(', ')}</p> : roles.map((r) => <Checkbox key={r.id} label={r.name} checked={roleIds.includes(r.id)} disabled={!canAssign} onChange={(e) => toggle(roleIds, setRoleIds, r.id, e.target.checked)} />)}
                </fieldset>
                <fieldset className="flex flex-col gap-1.5"><legend className="mb-1 text-sm font-medium text-ink">{t('ad.acc.branches')}</legend>
                    {branches.map((b) => <Checkbox key={b.id} label={b.name} checked={branchIds.includes(b.id)} disabled={!canAssign} onChange={(e) => toggle(branchIds, setBranchIds, b.id, e.target.checked)} />)}
                    {branchIds.length > 1 ? <div className="mt-2 max-w-xs"><Select label={t('ad.acc.defaultBranch')} value={def} disabled={!canAssign} onChange={(e) => setDef(e.target.value)} options={branches.filter((b) => branchIds.includes(b.id)).map((b) => ({ value: b.id, label: b.name }))} /></div> : null}
                </fieldset>
            </div>
            {canAssign ? <div className="mt-4 flex justify-end"><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="user-access-save">{t('ad.save')}</Button></div> : null}
        </Section>
    );
}

function Permissions({ user, overrides, effective, canAssign, onSaved }: { user: UserRow; overrides: Props['overrides']; effective: MatrixGroup[]; canAssign: boolean; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const initial = useMemo(() => {
        const m: Record<string, { mode: Mode; reason: string }> = {};
        for (const g of overrides.grants) m[g] = { mode: 'grant', reason: '' };
        for (const d of overrides.denies) m[d.permission] = { mode: 'deny', reason: d.reason ?? '' };
        return m;
    }, [overrides]);
    const [state, setState] = useState(initial);
    const [open, setOpen] = useState(false);
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const dirty = JSON.stringify(state) !== JSON.stringify(initial);
    const modeOf = (p: string): Mode => state[p]?.mode ?? 'default';
    const setMode = (p: string, mode: Mode) => setState((s) => { const { [p]: _x, ...rest } = s; void _x; return mode === 'default' ? rest : { ...rest, [p]: { mode, reason: s[p]?.reason ?? '' } }; });
    const save = async () => {
        setBusy(true); setErr(null);
        const grants = Object.entries(state).filter(([, v]) => v.mode === 'grant').map(([k]) => k);
        const denies = Object.entries(state).filter(([, v]) => v.mode === 'deny').map(([k, v]) => ({ permission: k, reason: v.reason || null }));
        try { await api.put(`/access/users/${user.id}/overrides`, { grants, denies }); toast.success(t('ad.saved')); onSaved(); } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    const counts = Object.values(state).reduce((a, v) => ({ ...a, [v.mode]: (a[v.mode as 'grant' | 'deny'] ?? 0) + 1 }), {} as Record<string, number>);
    return (
        <Section title={t('ad.acc.permTitle')} hint={t('ad.acc.permHint')} action={<Button size="sm" aria-expanded={open} onClick={() => setOpen((o) => !o)} data-testid="perm-toggle">{open ? t('ad.fewer') : t('ad.acc.permShow', { n: effective.reduce((n, g) => n + g.permissions.filter((p) => p.allowed).length, 0) })}</Button>}>
            {!open ? <p className="text-sm text-ink-2">{t('ad.acc.overrideSummary', { grants: counts.grant ?? 0, denies: counts.deny ?? 0 })}</p> : (
                <div className="flex flex-col gap-2">
                    <FormAlert message={err} />
                    {effective.map((g) => (
                        <details key={g.group} className="rounded-xl bg-active/60">
                            <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-2 rounded-xl px-4 py-2.5 text-sm font-medium text-ink hover:bg-hover">
                                <span>{humanise(g.group)}</span>
                                <span className="text-[13px] font-normal tabular-nums text-ink-2">{t('ad.acc.nOf', { n: g.permissions.filter((p) => p.allowed).length, total: g.permissions.length })}</span>
                            </summary>
                            <ul className="grid grid-cols-1 gap-2 px-4 pb-3 lg:grid-cols-2">
                                {g.permissions.map((p) => {
                                    const mode = modeOf(p.permission);
                                    return (
                                        <li key={p.permission} className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-surface px-3 py-2">
                                            <div className="min-w-0">
                                                <p className="flex items-center gap-1.5 text-sm font-medium text-ink">{p.allowed ? <CheckCircle2 className="size-4 text-success" aria-label={t('ad.acc.allowed')} /> : <ShieldOff className="size-4 text-ink-3" aria-label={t('ad.acc.notAllowed')} />}{humanise(p.permission.split('.').slice(1).join('.'))}</p>
                                                <p className="text-[12px] text-ink-2">{p.summary}</p>
                                            </div>
                                            {canAssign ? (
                                                <select aria-label={`${p.permission}`} value={mode} onChange={(e) => setMode(p.permission, e.target.value as Mode)} className="h-8 rounded-lg border border-[var(--border)] bg-surface px-2 text-[13px] text-ink">
                                                    <option value="default">{t('ad.acc.byRole')}</option><option value="grant">{t('ad.acc.grant')}</option><option value="deny">{t('ad.acc.deny')}</option>
                                                </select>
                                            ) : null}
                                            {mode === 'deny' && canAssign ? <Input label={t('ad.acc.denyReason')} value={state[p.permission]?.reason ?? ''} onChange={(e) => setState((s) => ({ ...s, [p.permission]: { mode: 'deny', reason: e.target.value } }))} /> : null}
                                        </li>
                                    );
                                })}
                            </ul>
                        </details>
                    ))}
                    {canAssign ? <StickyBar note={dirty ? t('ad.br.unsaved') : undefined}><Button variant="primary" loading={busy} disabled={!dirty} onClick={() => void save()} data-testid="perm-save">{t('ad.save')}</Button></StickyBar> : null}
                </div>
            )}
        </Section>
    );
}
