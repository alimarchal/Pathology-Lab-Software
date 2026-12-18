import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Lock, Search } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { humanise } from '@/components/admin/PermissionChecklist';
import { StickyBar } from '@/components/admin/kit';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';
import type { CatalogueGroup, RoleRow } from '@/types/access';

interface Props { role: RoleRow; catalogue: CatalogueGroup[]; landings: Array<{ key: string; label: string }> }

/**
 * One role, one page: details at the top, then a grouped permission matrix (a row per area, a toggle per action). Areas the plan or an owner
 * switch has turned off stay visible but disabled, with the reason, so nobody wonders where a permission went.
 */
export default function RoleShow({ role, catalogue, landings }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const editable = can('roles.manage') && !role.locked;
    const [name, setName] = useState(role.name);
    const [description, setDescription] = useState(role.description ?? '');
    const [landing, setLanding] = useState(role.landing ?? '');
    const [perms, setPerms] = useState<Set<string>>(new Set(role.permissions));
    const [q, setQ] = useState('');
    const [only, setOnly] = useState<'all' | 'on' | 'off'>('all');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [review, setReview] = useState(false);

    const original = useMemo(() => new Set(role.permissions), [role.permissions]);
    const added = [...perms].filter((p) => !original.has(p));
    const removed = [...original].filter((p) => !perms.has(p));
    const dirty = added.length + removed.length > 0 || name !== role.name || description !== (role.description ?? '') || landing !== (role.landing ?? '');

    const toggle = (names: string[], on: boolean) => setPerms((cur) => { const next = new Set(cur); for (const n of names) on ? next.add(n) : next.delete(n); return next; });

    const groups = useMemo(() => {
        const term = q.trim().toLowerCase();
        return catalogue.map((g) => ({ ...g, shown: g.permissions.filter((p) => {
            if (term && !`${g.group} ${g.label} ${p.action}`.toLowerCase().includes(term)) return false;
            if (only === 'on') return perms.has(p.name);
            if (only === 'off') return !perms.has(p.name);
            return true;
        }) })).filter((g) => g.shown.length > 0);
    }, [catalogue, q, only, perms]);

    const save = async () => {
        setBusy(true); setErr(null); setErrors({});
        try {
            await api.patch(`/access/roles/${role.id}`, { name, description: description || null, landing: landing || null, permissions: [...perms] });
            toast.success(t('ad.saved'));
            setReview(false);
            router.reload();
        } catch (e) {
            setReview(false);
            if (e instanceof HttpError && e.status === 422 && Object.keys(e.errors).length) setErrors(e.firstErrors); else setErr(e instanceof Error ? e.message : t('common.error'));
        } finally { setBusy(false); }
    };
    const remove = async () => {
        const r = await confirm({ title: t('ad.delete.title', { what: t('ad.acc.role') }), description: t('ad.acc.deleteRole'), danger: true, confirmLabel: t('ad.delete') });
        if (!r.confirmed) return;
        try { await api.delete(`/access/roles/${role.id}`); toast.success(t('ad.deleted')); router.visit('/access/roles'); } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); }
    };

    return (
        <AppLayout title={role.name} wide actions={<Link href="/access/roles" className="inline-flex h-10 items-center gap-1.5 rounded-[10px] px-3 text-sm text-ink-2 hover:bg-hover"><ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('ad.back')}</Link>}>
            <div className="mx-auto flex max-w-6xl flex-col gap-5">
                {role.locked ? <p role="note" className="flex items-center gap-2 rounded-xl bg-active px-4 py-3 text-[14px] text-ink-2"><Lock className="size-4 shrink-0" aria-hidden />{t('ad.acc.lockedHint')}</p> : null}
                <FormAlert message={err} />
                <section className="rounded-2xl bg-surface p-5 shadow-sm sm:p-6" aria-label={t('rm.details')}>
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <Input label={t('ad.f.name')} value={name} disabled={!editable} onChange={(e) => setName(e.target.value)} error={errors.name} />
                        <Select label={t('ad.acc.landing')} value={landing} disabled={!editable} onChange={(e) => setLanding(e.target.value)} hint={t('ad.acc.landingHint')} options={[{ value: '', label: t('ad.acc.landingDefault') }, ...landings.map((l) => ({ value: l.key, label: l.label }))]} />
                        <div className="md:col-span-2"><Textarea label={t('ad.f.description')} rows={2} value={description} disabled={!editable} onChange={(e) => setDescription(e.target.value)} /></div>
                    </div>
                </section>

                <section className="rounded-2xl bg-surface p-5 shadow-sm sm:p-6" aria-label={t('ad.acc.permissions')} data-testid="role-matrix">
                    <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="text-[16px] font-semibold text-ink">{t('ad.acc.permissions')}</h2>
                            <p className="text-[13px] text-ink-3">{t('ad.acc.nPerms', { n: perms.size })}</p>
                        </div>
                        <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
                            <div className="relative min-w-0 flex-1 sm:w-64 sm:flex-none">
                                <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                                <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('rm.search')} aria-label={t('rm.search')} className="h-11 w-full rounded-[10px] bg-surface ps-9 pe-3 text-[15px] text-ink shadow-[0_0_0_1px_var(--border-strong)] focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]" />
                            </div>
                            <div role="group" aria-label={t('rm.filter')} className="inline-flex gap-0.5 rounded-[10px] bg-active p-0.5">
                                {(['all', 'on', 'off'] as const).map((k) => (
                                    <button key={k} type="button" aria-pressed={only === k} onClick={() => setOnly(k)} className={cn('min-h-10 rounded-lg px-3 text-[13px] font-medium', only === k ? 'bg-surface text-ink shadow-sm' : 'text-ink-2')}>{t(`rm.f.${k}` as 'rm.f.all')}</button>
                                ))}
                            </div>
                        </div>
                    </div>
                    {groups.length === 0 ? <p className="py-6 text-center text-[14px] text-ink-3">{t('rm.none')}</p> : null}
                    <ul className="flex flex-col divide-y divide-line">
                        {groups.map((g) => {
                            const names = g.permissions.map((p) => p.name);
                            const count = names.filter((n) => perms.has(n)).length;
                            const off = g.module_enabled === false;
                            return (
                                <li key={g.group} className={cn('grid grid-cols-1 gap-2 py-3 md:grid-cols-[14rem_1fr]', off && 'opacity-70')} data-testid={`role-group-${g.group}`}>
                                    <div className="min-w-0">
                                        <p className="flex flex-wrap items-center gap-2 text-[15px] font-medium text-ink">{g.label}{off ? <Badge tone="warning">{t('rm.moduleOff')}</Badge> : null}</p>
                                        <p className="text-[12px] text-ink-3 tabular-nums">{t('ad.acc.nOf', { n: count, total: names.length })}</p>
                                        {off ? <p className="mt-1 text-[12px] text-ink-3">{t('rm.moduleOffHint')}</p> : null}
                                        {editable && !off ? (
                                            <p className="mt-1 flex gap-3 text-[12px]">
                                                <button type="button" className="min-h-8 text-accent hover:underline" onClick={() => toggle(names, true)}>{t('rm.all')}</button>
                                                <button type="button" className="min-h-8 text-ink-3 hover:underline" onClick={() => toggle(names, false)}>{t('rm.clear')}</button>
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="flex flex-wrap content-start gap-2">
                                        {g.shown.map((p) => {
                                            const on = perms.has(p.name);
                                            const featureOff = p.enabled === false && !off;
                                            return (
                                                <button key={p.name} type="button" role="switch" aria-checked={on} disabled={!editable || off || featureOff} onClick={() => toggle([p.name], !on)} title={featureOff ? t('rm.featureOff') : p.name}
                                                    className={cn('inline-flex min-h-10 items-center gap-1.5 rounded-full px-3.5 text-[13px] font-medium ring-1 transition disabled:cursor-not-allowed', on ? 'bg-accent-soft text-accent ring-[var(--accent)]' : 'bg-surface text-ink-2 ring-[var(--border-strong)]', editable && !off && !featureOff && 'hover:brightness-95')}>
                                                    <span className={cn('size-2 rounded-full', on ? 'bg-accent-solid' : 'bg-line-strong')} aria-hidden />{humanise(p.action)}{featureOff ? <span className="text-[11px] text-ink-3">({t('rm.featureOffShort')})</span> : null}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </section>

                {editable ? (
                    <StickyBar note={dirty ? t('rm.changes', { add: added.length, remove: removed.length }) : undefined}>
                        {role.users_count === 0 ? <Button variant="danger" className="me-auto" onClick={() => void remove()}>{t('ad.delete')}</Button> : null}
                        <Button variant="primary" disabled={!dirty} onClick={() => setReview(true)} data-testid="role-review">{t('rm.review')}</Button>
                    </StickyBar>
                ) : null}
            </div>

            <Sheet open={review} onClose={() => setReview(false)} title={t('rm.confirmTitle', { name: role.name })} description={role.users_count > 0 ? t('rm.confirmUsers', { n: role.users_count }) : undefined} placement="center"
                footer={<><Button onClick={() => setReview(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="role-save">{t('ad.save')}</Button></>}>
                <div className="flex flex-col gap-4 text-[14px]">
                    {added.length > 0 ? <div><p className="mb-1 font-medium text-success">{t('rm.adds', { n: added.length })}</p><p className="text-ink-2" dir="ltr">{added.join(', ')}</p></div> : null}
                    {removed.length > 0 ? <div><p className="mb-1 font-medium text-danger">{t('rm.removes', { n: removed.length })}</p><p className="text-ink-2" dir="ltr">{removed.join(', ')}</p></div> : null}
                    {added.length + removed.length === 0 ? <p className="text-ink-2">{t('rm.detailsOnly')}</p> : null}
                </div>
            </Sheet>
        </AppLayout>
    );
}
