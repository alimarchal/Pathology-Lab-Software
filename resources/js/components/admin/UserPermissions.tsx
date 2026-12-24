import { useMemo, useState } from 'react';
import { Ban, Check, ChevronDown, Search, X } from 'lucide-react';
import { StickyBar, useUnsavedGuard } from '@/components/admin/kit';
import { FormAlert } from '@/components/form';
import { Badge, Button, Card, Sheet, Tabs, controlClass, useToast } from '@/components/ui';
import { permissionAction, permissionGroup, permissionLabel } from '@/lib/admin/permissionText';
import { cn } from '@/lib/cn';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { Explain, MatrixGroup, UserOverrides, UserRow } from '@/types/access';

type Mode = 'default' | 'grant' | 'deny';
type Filter = 'all' | 'allowed' | 'blocked' | 'overridden' | 'planoff';
type State = Record<string, { mode: Mode; reason: string }>;

const FILTERS: ReadonlyArray<Filter> = ['all', 'allowed', 'blocked', 'overridden', 'planoff'];
const MODES: ReadonlyArray<Mode> = ['default', 'grant', 'deny'];

/**
 * What one person can do and why. The role decides; "Allow" and "Block" are exceptions for this person alone. Areas start closed; search and
 * filters open them. Changes are collected and applied after a sheet that lists exactly what will change.
 */
export function UserPermissions({ user, overrides, effective, canAssign, onSaved }: { user: UserRow; overrides: UserOverrides; effective: MatrixGroup[]; canAssign: boolean; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const initial = useMemo<State>(() => Object.fromEntries([
        ...overrides.grants.map((g) => [g, { mode: 'grant' as const, reason: '' }] as const),
        ...overrides.denies.map((d) => [d.permission, { mode: 'deny' as const, reason: d.reason ?? '' }] as const),
    ]), [overrides]);
    const [state, setState] = useState<State>(initial);
    const [q, setQ] = useState('');
    const [filter, setFilter] = useState<Filter>('all');
    const [expanded, setExpanded] = useState<ReadonlySet<string>>(new Set());
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [review, setReview] = useState(false);

    const modeIn = (s: State, p: string): Mode => s[p]?.mode ?? 'default';
    const changed = Object.keys({ ...initial, ...state }).filter((p) => modeIn(state, p) !== modeIn(initial, p) || (modeIn(state, p) === 'deny' && state[p]?.reason !== initial[p]?.reason));
    useUnsavedGuard(changed.length > 0);

    /** Result after the change; an area that is off for the lab stays off whatever is chosen. */
    const after = (p: Explain): boolean => {
        const m = modeIn(state, p.permission);
        return p.module_enabled && m !== 'deny' && (m === 'grant' || p.via_roles.length > 0);
    };
    const why = (p: Explain): string => {
        const m = modeIn(state, p.permission);
        const reason = state[p.permission]?.reason ?? '';
        if (!p.module_enabled) return t('why.off');
        if (m === 'deny') return reason ? t('why.denyReason', { reason }) : t('why.deny');
        if (p.via_roles.length > 0) return t('why.role', { roles: p.via_roles.join(', ') });
        return m === 'grant' ? t('why.grant') : t('why.none');
    };
    const setMode = (p: string, mode: Mode) => setState((s) => {
        const next = { ...s };
        if (mode === 'default') delete next[p];
        else next[p] = { mode, reason: s[p]?.reason ?? '' };
        return next;
    });

    const term = q.trim().toLocaleLowerCase();
    const groups = effective.map((g) => ({
        ...g,
        shown: g.permissions.filter((p) => {
            if (term && !`${p.permission} ${permissionLabel(p.permission)}`.toLocaleLowerCase().includes(term)) return false;
            if (filter === 'allowed') return after(p);
            if (filter === 'blocked') return !after(p);
            if (filter === 'planoff') return !p.module_enabled;
            return filter === 'all' || modeIn(state, p.permission) !== 'default';
        }),
    })).filter((g) => g.shown.length > 0);
    const isOpen = (g: string) => term !== '' || filter !== 'all' || expanded.has(g);
    const flip = (g: string) => setExpanded((e) => { const n = new Set(e); if (!n.delete(g)) n.add(g); return n; });

    const save = async () => {
        setBusy(true); setErr(null);
        const of = (m: Mode) => Object.entries(state).filter(([, v]) => v.mode === m);
        try {
            await api.put(`/access/users/${user.id}/overrides`, { grants: of('grant').map(([k]) => k), denies: of('deny').map(([permission, v]) => ({ permission, reason: v.reason || null })) });
            toast.success(t('ad.saved'));
            onSaved();
        } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); setReview(false); }
    };
    const label = (m: Mode) => t(`um.m.${m}` as MessageKey);

    return (
        <div className="flex flex-col gap-4">
            <FormAlert message={err} />
            <Card data-testid="perm-matrix">
                <div className="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3 sm:px-5">
                    <div className="relative min-w-0 flex-1 basis-56 sm:max-w-sm">
                        <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('rm.search')} aria-label={t('rm.search')} className="h-9 w-full rounded-[10px] bg-active ps-9 pe-3 text-sm text-ink placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]" data-testid="perm-search" />
                    </div>
                    <div className="min-w-0 max-w-full [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs<Filter> value={filter} onChange={setFilter} items={FILTERS.filter((k) => k !== 'planoff' || effective.some((g) => g.permissions.some((p) => !p.module_enabled))).map((k) => ({ key: k, label: t(`um.f.${k}` as MessageKey), count: k === 'overridden' ? Object.keys(state).length : undefined }))} /></div>
                </div>
                {groups.length === 0 ? <p className="py-10 text-center text-sm text-ink-3">{t('rm.none')}</p> : null}
                <ul className="divide-y divide-line">
                    {groups.map((g) => {
                        const off = g.permissions.every((p) => !p.module_enabled);
                        return (
                            <li key={g.group}>
                                <button type="button" aria-expanded={isOpen(g.group)} onClick={() => flip(g.group)} className="flex min-h-11 w-full items-center gap-3 px-4 py-2 text-start hover:bg-hover sm:px-5">
                                    <ChevronDown className={cn('size-4 shrink-0 text-ink-3 transition-transform', !isOpen(g.group) && '-rotate-90 rtl:rotate-90')} aria-hidden />
                                    <span className="min-w-0 flex-1 text-[14px] font-medium text-ink">{permissionGroup(g.group)}</span>
                                    {off ? <Badge>{t('rm.moduleOff')}</Badge> : <span className="text-[13px] text-ink-3 tabular-nums">{t('ad.acc.nOf', { n: g.permissions.filter(after).length, total: g.permissions.length })}</span>}
                                </button>
                                {isOpen(g.group) ? (
                                    <ul className="pb-2">
                                        {g.shown.map((p) => {
                                            const m = modeIn(state, p.permission);
                                            const on = after(p);
                                            const Icon = on ? Check : m === 'deny' ? Ban : X;
                                            return (
                                                <li key={p.permission} className={cn('flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-2 sm:ps-12 sm:pe-5', m !== modeIn(initial, p.permission) && 'bg-accent-soft/50')} data-testid={`perm-row-${p.permission}`}>
                                                    <span className={cn('grid size-6 shrink-0 place-items-center rounded-full', on ? 'bg-success-soft text-success' : m === 'deny' ? 'bg-danger-soft text-danger' : 'bg-active text-ink-3')}>
                                                        <Icon className="size-3.5" aria-hidden /><span className="sr-only">{on ? t('ad.acc.allowed') : t('ad.acc.notAllowed')}</span>
                                                    </span>
                                                    <span className="min-w-0 flex-1 basis-40" title={p.permission}>
                                                        <span className="block text-[14px] text-ink">{permissionAction(p.permission.split('.').slice(1).join('.'))}</span>
                                                        <span className="block text-[12px] text-ink-3">{why(p)}</span>
                                                    </span>
                                                    {canAssign && p.module_enabled ? (
                                                        <span role="radiogroup" aria-label={permissionLabel(p.permission)} className="inline-flex shrink-0 gap-0.5 rounded-[10px] bg-active p-0.5">
                                                            {MODES.map((k) => (
                                                                <button key={k} type="button" role="radio" aria-checked={m === k} onClick={() => setMode(p.permission, k)} className={cn('h-7 rounded-lg px-2.5 text-[12px] font-medium transition', m !== k ? 'text-ink-2 hover:text-ink' : k === 'deny' ? 'bg-danger-soft text-danger shadow-sm' : k === 'grant' ? 'bg-success-soft text-success shadow-sm' : 'bg-surface text-ink shadow-sm')}>{label(k)}</button>
                                                            ))}
                                                        </span>
                                                    ) : null}
                                                    {m === 'deny' && canAssign ? <input aria-label={t('ad.acc.denyReason')} placeholder={t('ad.acc.denyReason')} className={cn(controlClass, 'h-9 w-full sm:ms-9')} maxLength={255} value={state[p.permission]?.reason ?? ''} onChange={(e) => setState((s) => ({ ...s, [p.permission]: { mode: 'deny', reason: e.target.value } }))} /> : null}
                                                </li>
                                            );
                                        })}
                                    </ul>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>
            </Card>
            {changed.length > 0 ? (
                <StickyBar note={t('um.pending', { n: changed.length })}>
                    <Button onClick={() => setState(initial)}>{t('ro.discard')}</Button>
                    <Button variant="primary" onClick={() => setReview(true)} data-testid="perm-save">{t('rm.review')}</Button>
                </StickyBar>
            ) : null}

            <Sheet open={review} onClose={() => setReview(false)} title={t('um.confirmTitle', { name: user.name })} placement="center"
                footer={<><Button onClick={() => setReview(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="perm-confirm">{t('ad.save')}</Button></>}>
                <ul className="flex flex-col divide-y divide-line text-[14px]" data-testid="perm-changes">
                    {changed.map((p) => (
                        <li key={p} className="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span className="min-w-0 break-words">{permissionLabel(p)}</span>
                            <span className="shrink-0 text-ink-2">{label(modeIn(initial, p))} <span aria-hidden className="inline-block rtl:rotate-180">→</span><span className="sr-only">{t('um.to')}</span> <strong className="text-ink">{label(modeIn(state, p))}</strong></span>
                        </li>
                    ))}
                </ul>
            </Sheet>
        </div>
    );
}
