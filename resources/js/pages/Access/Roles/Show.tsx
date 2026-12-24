import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Copy, Lock, Pencil, Search, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { RowActions } from '@/components/datalist/RowActions';
import { FormAlert, useConfirm } from '@/components/form';
import { RoleSheet, type Landing } from '@/components/admin/RoleSheet';
import { StickyBar, useUnsavedGuard } from '@/components/admin/kit';
import { Badge, Button, Card, Sheet, Switch, Tabs, useToast } from '@/components/ui';
import { permissionAction, permissionGroup, permissionLabel } from '@/lib/admin/permissionText';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';
import type { CatalogueGroup, RoleRow } from '@/types/access';

type Only = 'all' | 'on' | 'off';
const ONLY: ReadonlyArray<Only> = ['all', 'on', 'off'];

/**
 * One role: a row per area, a switch per action. Areas the plan or an owner switch has turned off stay visible but disabled, with the reason,
 * so nobody wonders where a permission went. Changes are reviewed before they are saved.
 */
export default function RoleShow({ role, catalogue, landings }: { role: RoleRow; catalogue: CatalogueGroup[]; landings: Landing[] }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const manage = can('roles.manage');
    const editable = manage && !role.locked;
    const original = useMemo(() => new Set(role.permissions), [role.permissions]);
    const [perms, setPerms] = useState<ReadonlySet<string>>(original);
    const [q, setQ] = useState('');
    const [only, setOnly] = useState<Only>('all');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [sheet, setSheet] = useState<'review' | 'details' | 'copy' | null>(null);
    const close = () => setSheet(null);

    const added = [...perms].filter((p) => !original.has(p));
    const removed = [...original].filter((p) => !perms.has(p));
    const dirty = added.length + removed.length > 0;
    useUnsavedGuard(dirty);

    const toggle = (names: string[], on: boolean) => setPerms((cur) => {
        const next = new Set(cur);
        names.forEach((n) => (on ? next.add(n) : next.delete(n)));
        return next;
    });

    const term = q.trim().toLocaleLowerCase();
    const groups = catalogue.map((g) => ({
        ...g,
        shown: g.permissions.filter((p) => (!term || `${p.name} ${permissionLabel(p.name)}`.toLocaleLowerCase().includes(term)) && (only === 'all' || perms.has(p.name) === (only === 'on'))),
    })).filter((g) => g.shown.length > 0);

    const save = async () => {
        setBusy(true); setErr(null);
        try {
            await api.patch(`/access/roles/${role.id}`, { permissions: [...perms] });
            toast.success(t('ad.saved'));
            router.reload();
        } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); close(); }
    };
    const remove = async () => {
        const r = await confirm({ title: t('ad.delete.title', { what: t('ad.acc.role') }), description: t('ad.acc.deleteRole'), danger: true, confirmLabel: t('ad.delete') });
        if (!r.confirmed) return;
        try { await api.delete(`/access/roles/${role.id}`); toast.success(t('ad.deleted')); router.visit('/access/roles'); } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); }
    };

    return (
        <AppLayout
            title={role.name}
            subtitle={
                <span className="flex flex-col gap-1">
                    {role.description ? <span>{role.description}</span> : null}
                    <span className="flex flex-wrap items-center gap-2">{t('ro.subtitle', { users: role.users_count, perms: perms.size })}{role.locked ? <Badge><Lock className="size-3" aria-hidden />{t('ad.acc.lockedHint')}</Badge> : null}</span>
                </span>
            }
            actions={manage ? (
                <>
                    {editable ? <Button icon={<Pencil className="size-4" aria-hidden />} onClick={() => setSheet('details')} data-testid="role-details">{t('ro.edit')}</Button> : null}
                    <RowActions actions={[
                        { key: 'copy', label: t('ro.copy'), icon: <Copy className="size-4 text-ink-3" aria-hidden />, onClick: () => setSheet('copy') },
                        { key: 'delete', label: t('ad.delete'), icon: <Trash2 className="size-4" aria-hidden />, danger: true, onClick: () => void remove(), hidden: role.locked || role.users_count > 0 },
                    ]} />
                </>
            ) : undefined}
        >
            <div className="flex flex-col gap-4">
                <FormAlert message={err} />
                <Card data-testid="role-matrix">
                    <div className="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3 sm:px-5">
                        <div className="relative min-w-0 flex-1 basis-56 sm:max-w-sm">
                            <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('rm.search')} aria-label={t('rm.search')} className="h-9 w-full rounded-[10px] bg-active ps-9 pe-3 text-sm text-ink placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]" />
                        </div>
                        <div className="min-w-0 max-w-full [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs<Only> value={only} onChange={setOnly} items={ONLY.map((k) => ({ key: k, label: t(`rm.f.${k}` as MessageKey) }))} /></div>
                    </div>
                    {groups.length === 0 ? <p className="py-10 text-center text-sm text-ink-3">{t('rm.none')}</p> : null}
                    <ul className="divide-y divide-line">
                        {groups.map((g) => {
                            const off = g.module_enabled === false;
                            const usable = g.permissions.filter((p) => p.enabled !== false).map((p) => p.name);
                            const count = g.permissions.filter((p) => perms.has(p.name)).length;
                            const all = usable.length > 0 && usable.every((n) => perms.has(n));
                            return (
                                <li key={g.group} className="grid grid-cols-1 gap-x-6 gap-y-2 px-4 py-3 sm:px-5 md:grid-cols-[12rem_minmax(0,1fr)]" data-testid={`role-group-${g.group}`}>
                                    <div className="flex min-w-0 items-baseline justify-between gap-2 md:flex-col md:justify-start md:gap-0.5 md:pt-1">
                                        <h2 className="text-[14px] font-semibold text-ink">{permissionGroup(g.group)}</h2>
                                        <p className="flex items-center gap-2 text-[12px] text-ink-3 tabular-nums">
                                            {off ? <Badge>{t('rm.moduleOff')}</Badge> : t('ad.acc.nOf', { n: count, total: g.permissions.length })}
                                            {editable && !off && usable.length > 1 ? <button type="button" className="rounded font-medium text-accent hover:underline" aria-label={`${all ? t('rm.clear') : t('rm.all')}: ${permissionGroup(g.group)}`} onClick={() => toggle(usable, !all)}>{all ? t('rm.clear') : t('rm.all')}</button> : null}
                                        </p>
                                    </div>
                                    <ul className="grid grid-cols-1 gap-x-6 min-[480px]:grid-cols-2 xl:grid-cols-3">
                                        {g.shown.map((p) => {
                                            const on = perms.has(p.name);
                                            const featureOff = p.enabled === false && !off;
                                            const disabled = !editable || off || featureOff;
                                            return (
                                                <li key={p.name} className={cn('flex min-h-9 items-center gap-2.5 text-[13.5px]', (off || featureOff) && 'opacity-60')} title={off ? t('rm.moduleOffHint') : featureOff ? t('rm.featureOff') : undefined}>
                                                    <Switch checked={on} disabled={disabled} onChange={(v) => toggle([p.name], v)} label={permissionLabel(p.name)} />
                                                    <span className={cn('min-w-0', on ? 'text-ink' : 'text-ink-2', on !== original.has(p.name) && 'font-semibold text-accent')}>{permissionAction(p.action)}{featureOff ? <span className="text-ink-3"> ({t('rm.featureOffShort')})</span> : null}</span>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                </li>
                            );
                        })}
                    </ul>
                </Card>

                {editable && dirty ? (
                    <StickyBar note={t('rm.changes', { add: added.length, remove: removed.length })}>
                        <Button onClick={() => setPerms(original)}>{t('ro.discard')}</Button>
                        <Button variant="primary" onClick={() => setSheet('review')} data-testid="role-review">{t('rm.review')}</Button>
                    </StickyBar>
                ) : null}
            </div>

            <Sheet open={sheet === 'review'} onClose={close} title={t('rm.confirmTitle', { name: role.name })} description={role.users_count > 0 ? t('rm.confirmUsers', { n: role.users_count }) : undefined} placement="center"
                footer={<><Button onClick={close}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="role-save">{t('ad.save')}</Button></>}>
                <div className="flex flex-col gap-4 text-[14px]">
                    {[{ names: added, title: t('rm.adds', { n: added.length }), tone: 'text-success' }, { names: removed, title: t('rm.removes', { n: removed.length }), tone: 'text-danger' }].filter((b) => b.names.length > 0).map((b) => (
                        <div key={b.title}>
                            <p className={cn('mb-1 font-medium', b.tone)}>{b.title}</p>
                            <ul className="flex flex-col gap-0.5 text-ink-2">{b.names.map((n) => <li key={n}>{permissionLabel(n)}</li>)}</ul>
                        </div>
                    ))}
                </div>
            </Sheet>
            {sheet === 'details' ? <RoleSheet edit={role} landings={landings} onClose={close} onSaved={() => { close(); router.reload(); }} /> : null}
            {sheet === 'copy' ? <RoleSheet base={role} landings={landings} onClose={close} onSaved={(id) => { close(); router.visit(id ? `/access/roles/${id}` : '/access/roles'); }} /> : null}
        </AppLayout>
    );
}
