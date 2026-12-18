import { useEffect, useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Ban, CheckCircle2, KeyRound, Search } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Checkbox, Input, Select, Sheet, useToast } from '@/components/ui';
import { cn } from '@/lib/cn';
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
    const [confirming, setConfirming] = useState(false);
    const toggle = (list: string[], set: (v: string[]) => void, id: string, on: boolean) => set(on ? [...list, id] : list.filter((x) => x !== id));
    const save = async () => {
        setBusy(true); setErr(null);
        try {
            if (roles.length) await api.put(`/access/users/${user.id}/roles`, { role_ids: roleIds });
            await api.put(`/access/users/${user.id}/branches`, { branch_ids: branchIds, default_branch_id: branchIds.includes(def) ? def : (branchIds[0] ?? null) });
            toast.success(t('ad.saved')); setConfirming(false); onSaved();
        } catch (e) { setConfirming(false); setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    const nameOf = (id: string) => roles.find((r) => r.id === id)?.name ?? id;
    const roleAdds = roleIds.filter((id) => !user.role_ids.includes(id)).map(nameOf);
    const roleDrops = user.role_ids.filter((id) => !roleIds.includes(id)).map(nameOf);
    const oldBranches = user.branches.map((b) => b.id);
    const brAdds = branchIds.filter((id) => !oldBranches.includes(id)).map((id) => branches.find((b) => b.id === id)?.name ?? id);
    const brDrops = oldBranches.filter((id) => !branchIds.includes(id)).map((id) => branches.find((b) => b.id === id)?.name ?? id);
    const accessDirty = roleAdds.length + roleDrops.length + brAdds.length + brDrops.length > 0 || def !== (user.default_branch_id ?? user.branches[0]?.id ?? '');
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
            {canAssign ? <div className="mt-4 flex justify-end"><Button variant="primary" disabled={!accessDirty} onClick={() => setConfirming(true)} data-testid="user-access-save">{t('ad.save')}</Button></div> : null}
            <Sheet open={confirming} onClose={() => setConfirming(false)} title={t('um.accessConfirm', { name: user.name })} description={t('um.accessConfirmBody')} placement="center"
                footer={<><Button onClick={() => setConfirming(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="user-access-confirm">{t('ad.save')}</Button></>}>
                <ul className="flex flex-col gap-2 text-[14px]">
                    {roleAdds.map((n) => <li key={`ra${n}`} className="text-success">+ {t('ad.acc.roles')}: {n}</li>)}
                    {roleDrops.map((n) => <li key={`rd${n}`} className="text-danger">− {t('ad.acc.roles')}: {n}</li>)}
                    {brAdds.map((n) => <li key={`ba${n}`} className="text-success">+ {t('ad.acc.branches')}: {n}</li>)}
                    {brDrops.map((n) => <li key={`bd${n}`} className="text-danger">− {t('ad.acc.branches')}: {n}</li>)}
                </ul>
            </Sheet>
        </Section>
    );
}

type Filter = 'all' | 'allowed' | 'blocked' | 'overridden' | 'planoff';

/**
 * ONE matrix per person: what their roles give, what is overridden for them personally, the real result and why. Search and filters keep
 * 200+ permissions manageable; changes are collected and applied after a confirmation sheet that lists exactly what will change.
 */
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
    const [q, setQ] = useState('');
    const [filter, setFilter] = useState<Filter>('all');
    const [expanded, setExpanded] = useState<Set<string>>(new Set());
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [confirm, setConfirm] = useState(false);
    const modeOf = (p: string): Mode => state[p]?.mode ?? 'default';
    const was = (p: string): Mode => initial[p]?.mode ?? 'default';
    const setMode = (p: string, mode: Mode) => setState((s) => { const { [p]: _x, ...rest } = s; void _x; return mode === 'default' ? rest : { ...rest, [p]: { mode, reason: s[p]?.reason ?? '' } }; });
    const changed = Object.keys({ ...initial, ...state }).filter((p) => (state[p]?.mode ?? 'default') !== (initial[p]?.mode ?? 'default') || (state[p]?.mode === 'deny' && state[p]?.reason !== (initial[p]?.reason ?? '')));
    const dirty = changed.length > 0;

    /** What the person would be able to do after the change (module-off stays off whatever is chosen). */
    const after = (p: MatrixGroup['permissions'][number]): boolean => {
        const m = modeOf(p.permission);
        if (!p.module_enabled) return false;
        if (m === 'deny') return false;
        return m === 'grant' || p.via_roles.length > 0;
    };

    const rows = useMemo(() => {
        const term = q.trim().toLowerCase();
        return effective.map((g) => ({ ...g, shown: g.permissions.filter((p) => {
            if (term && !`${p.permission} ${p.summary}`.toLowerCase().includes(term)) return false;
            const m = state[p.permission]?.mode ?? 'default';
            if (filter === 'allowed') return after(p);
            if (filter === 'blocked') return !after(p);
            if (filter === 'overridden') return m !== 'default';
            if (filter === 'planoff') return !p.module_enabled;
            return true;
        }) })).filter((g) => g.shown.length > 0);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [effective, q, filter, state]);

    const save = async () => {
        setBusy(true); setErr(null);
        const grants = Object.entries(state).filter(([, v]) => v.mode === 'grant').map(([k]) => k);
        const denies = Object.entries(state).filter(([, v]) => v.mode === 'deny').map(([k, v]) => ({ permission: k, reason: v.reason || null }));
        try { await api.put(`/access/users/${user.id}/overrides`, { grants, denies }); toast.success(t('ad.saved')); setConfirm(false); onSaved(); } catch (e) { setConfirm(false); setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    const open = (g: string) => q.trim() !== '' || filter !== 'all' || expanded.has(g);
    const total = effective.reduce((n, g) => n + g.permissions.filter((p) => p.allowed).length, 0);
    const label = (m: Mode) => (m === 'default' ? t('ad.acc.byRole') : m === 'grant' ? t('ad.acc.grant') : t('ad.acc.deny'));

    return (
        <Section title={t('ad.acc.permTitle')} hint={t('um.matrixHint', { n: total })}>
            <FormAlert message={err} />
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <div className="relative min-w-0 flex-1 sm:max-w-xs">
                    <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                    <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('rm.search')} aria-label={t('rm.search')} className="h-11 w-full rounded-[10px] bg-surface ps-9 pe-3 text-[15px] text-ink shadow-[0_0_0_1px_var(--border-strong)] focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]" data-testid="perm-search" />
                </div>
                <div role="group" aria-label={t('rm.filter')} className="flex max-w-full gap-0.5 overflow-x-auto rounded-[10px] bg-active p-0.5">
                    {(['all', 'allowed', 'blocked', 'overridden', 'planoff'] as const).map((k) => (
                        <button key={k} type="button" aria-pressed={filter === k} onClick={() => setFilter(k)} className={cn('min-h-10 shrink-0 rounded-lg px-3 text-[13px] font-medium', filter === k ? 'bg-surface text-ink shadow-sm' : 'text-ink-2')}>{t(`um.f.${k}` as MessageKey)}</button>
                    ))}
                </div>
            </div>
            <p className="mb-3 hidden grid-cols-[14rem_minmax(8rem,1fr)_16rem_7rem_minmax(10rem,1.6fr)] gap-3 px-3 text-[12px] font-semibold tracking-wide text-ink-3 uppercase lg:grid" aria-hidden>
                <span>{t('um.c.permission')}</span><span>{t('um.c.fromRole')}</span><span>{t('um.c.override')}</span><span>{t('um.c.result')}</span><span>{t('um.c.why')}</span>
            </p>
            {rows.length === 0 ? <p className="py-6 text-center text-sm text-ink-3">{t('rm.none')}</p> : null}
            <div className="flex flex-col gap-2" data-testid="perm-matrix">
                {rows.map((g) => (
                    <div key={g.group} className="rounded-xl bg-active/60">
                        <button type="button" aria-expanded={open(g.group)} onClick={() => setExpanded((e) => { const n = new Set(e); if (n.has(g.group)) n.delete(g.group); else n.add(g.group); return n; })} className="flex min-h-11 w-full items-center justify-between gap-2 rounded-xl px-4 py-2.5 text-start text-sm font-medium text-ink hover:bg-hover">
                            <span>{humanise(g.group)}{g.module && !g.permissions[0]?.module_enabled ? <span className="ms-2"><Badge tone="warning">{t('rm.moduleOff')}</Badge></span> : null}</span>
                            <span className="text-[13px] font-normal tabular-nums text-ink-2">{t('ad.acc.nOf', { n: g.permissions.filter((p) => after(p)).length, total: g.permissions.length })}</span>
                        </button>
                        {open(g.group) ? (
                            <ul className="flex flex-col gap-1.5 px-2 pb-3 sm:px-3">
                                {g.shown.map((p) => {
                                    const m = modeOf(p.permission);
                                    const next = after(p);
                                    const moduleOff = !p.module_enabled;
                                    return (
                                        <li key={p.permission} className={cn('grid grid-cols-1 items-center gap-2 rounded-lg bg-surface px-3 py-2.5 lg:grid-cols-[14rem_minmax(8rem,1fr)_16rem_7rem_minmax(10rem,1.6fr)] lg:gap-3', m !== was(p.permission) && 'ring-2 ring-[var(--accent)]')} data-testid={`perm-row-${p.permission}`}>
                                            <p className="min-w-0 text-[14px] font-medium break-words text-ink">{humanise(p.permission.split('.').slice(1).join('.'))}<span className="block text-[11px] font-normal text-ink-3" dir="ltr">{p.permission}</span></p>
                                            <p className="flex flex-wrap gap-1 text-[12px]">{p.via_roles.length > 0 ? p.via_roles.map((r) => <Badge key={r}>{r}</Badge>) : <span className="text-ink-3">{t('um.noRole')}</span>}</p>
                                            <div>
                                                {canAssign && !moduleOff ? (
                                                    <div role="radiogroup" aria-label={p.permission} className="inline-flex gap-0.5 rounded-[10px] bg-active p-0.5">
                                                        {(['default', 'grant', 'deny'] as const).map((k) => (
                                                            <button key={k} type="button" role="radio" aria-checked={m === k} onClick={() => setMode(p.permission, k)} className={cn('min-h-10 rounded-lg px-2.5 text-[12px] font-medium', m === k ? (k === 'deny' ? 'bg-danger-soft text-danger shadow-sm' : k === 'grant' ? 'bg-success-soft text-success shadow-sm' : 'bg-surface text-ink shadow-sm') : 'text-ink-2')}>{label(k)}</button>
                                                        ))}
                                                    </div>
                                                ) : <span className="text-[13px] text-ink-3">{moduleOff ? t('rm.moduleOff') : label(m)}</span>}
                                            </div>
                                            <p>{next ? <Badge tone="success" dot>{t('ad.acc.allowed')}</Badge> : <Badge tone="neutral" dot>{t('ad.acc.notAllowed')}</Badge>}{next !== p.allowed ? <span className="mt-1 block text-[11px] text-ink-3">{t('um.was', { v: p.allowed ? t('ad.acc.allowed') : t('ad.acc.notAllowed') })}</span> : null}</p>
                                            <div className="min-w-0 text-[12px] text-ink-2">
                                                {p.summary}
                                                {m === 'deny' && canAssign ? <Input label={t('ad.acc.denyReason')} value={state[p.permission]?.reason ?? ''} onChange={(e) => setState((s) => ({ ...s, [p.permission]: { mode: 'deny', reason: e.target.value } }))} /> : null}
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        ) : null}
                    </div>
                ))}
            </div>
            {canAssign ? <StickyBar note={dirty ? t('um.pending', { n: changed.length }) : undefined}><Button variant="primary" disabled={!dirty} onClick={() => setConfirm(true)} data-testid="perm-save">{t('rm.review')}</Button></StickyBar> : null}

            <Sheet open={confirm} onClose={() => setConfirm(false)} title={t('um.confirmTitle', { name: user.name })} description={t('um.confirmBody')} placement="center"
                footer={<><Button onClick={() => setConfirm(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="perm-confirm">{t('ad.save')}</Button></>}>
                <ul className="flex flex-col divide-y divide-line text-[14px]" data-testid="perm-changes">
                    {changed.map((p) => (
                        <li key={p} className="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span className="min-w-0 break-words" dir="ltr">{p}</span>
                            <span className="shrink-0 text-ink-2">{label(was(p))} <span aria-hidden>→</span><span className="sr-only">{t('um.to')}</span> <strong className="text-ink">{label(modeOf(p))}</strong></span>
                        </li>
                    ))}
                </ul>
            </Sheet>
        </Section>
    );
}
