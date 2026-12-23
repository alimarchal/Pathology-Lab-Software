import { useState, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { DoorClosed, DoorOpen, Pencil } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { RowActions } from '@/components/datalist/RowActions';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Checkbox, LinkButton, SettingRow, SettingsGroup, controlClass, useToast } from '@/components/ui';
import { StickyBar, useUnsavedGuard } from '@/components/admin/kit';
import { api, HttpError } from '@/lib/http';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { BranchForm, type BranchFull } from './Index';

interface Props {
    branch: BranchFull;
    staff: Array<{ id: string; name: string; email: string; is_active: boolean }>;
    users: Array<{ id: string; name: string; email: string }>;
    branding_override: { id: string; name: string } | null;
    price_lists: Array<{ id: string; name: string }>;
}

export default function BranchShow({ branch, staff, users, branding_override, price_lists }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const manage = can('branches.manage');
    const current = staff.map((s) => s.id);
    const [editing, setEditing] = useState(false);
    const [picked, setPicked] = useState<string[]>(current);
    const [q, setQ] = useState('');
    const [err, setErr] = useState<string | null>(null);
    const reload = () => router.reload();
    const run = async (fn: () => Promise<unknown>) => { setErr(null); try { await fn(); toast.success(t('ad.saved')); reload(); } catch (e) { setErr(e instanceof HttpError ? e.message : t('common.error')); } };
    const toggleOpen = async () => {
        if (!branch.closed_at) { const r = await confirm({ title: t('ad.acc.closeTitle'), description: t('ad.acc.closeBody'), confirmLabel: t('ad.acc.close'), danger: true }); if (!r.confirmed) return; }
        await run(() => api.post(`/access/branches/${branch.id}/${branch.closed_at ? 'reopen' : 'close'}`));
    };
    const dirty = picked.length !== current.length || picked.some((id) => !current.includes(id));
    useUnsavedGuard(dirty);
    const shown = users.filter((u) => `${u.name} ${u.email}`.toLocaleLowerCase().includes(q.trim().toLocaleLowerCase()));
    return (
        <AppLayout
            title={branch.name}
            subtitle={
                <span className="flex flex-wrap items-center gap-2">
                    {branch.closed_at ? <Badge dot tone="warning">{t('ad.acc.closedOn', { d: formatDate(branch.closed_at) })}</Badge> : <Badge dot tone="success">{t('ad.acc.open')}</Badge>}
                    {branch.is_main ? <Badge tone="accent">{t('ad.acc.main')}</Badge> : null}
                    <span className="ltr-iso">{branch.code}</span>
                </span>
            }
            actions={manage ? (
                <>
                    <Button icon={<Pencil className="size-4" aria-hidden />} onClick={() => setEditing(true)} data-testid="branch-edit">{t('ad.edit')}</Button>
                    <RowActions actions={[{ key: 'open', hidden: branch.is_main, danger: !branch.closed_at, label: branch.closed_at ? t('ad.acc.reopen') : t('ad.acc.close'), icon: branch.closed_at ? <DoorOpen className="size-4 text-ink-3" aria-hidden /> : <DoorClosed className="size-4" aria-hidden />, onClick: () => void toggleOpen() }]} />
                </>
            ) : undefined}
        >
            <div className="flex flex-col gap-6">
                <FormAlert message={err} />
                <div className="grid grid-cols-1 items-start gap-6 xl:grid-cols-2">
                    <SettingsGroup title={t('ad.acc.details')}>
                        <Fact label={t('ad.f.phone')} value={branch.phone ? <span className="ltr-iso">{branch.phone}</span> : null} />
                        <Fact label={t('ad.acc.email')} value={branch.email ? <span className="ltr-iso">{branch.email}</span> : null} />
                        <Fact label={t('ad.f.address')} value={[branch.address, branch.city].filter(Boolean).join(', ')} />
                        <Fact label={t('ad.acc.prefix')} value={branch.numbering_prefix} />
                        <Fact label={t('ad.acc.priceList')} value={price_lists.find((p) => p.id === branch.price_list_id)?.name ?? t('ad.acc.companyPrices')} />
                        <SettingRow label={t('ad.acc.brandingTitle')} help={branding_override ? branding_override.name : t('ad.acc.sharedBranding')} inline>
                            {branding_override ? (can('branding.view') ? <LinkButton href="/branding" size="sm">{t('ad.acc.openDesigner')}</LinkButton> : null)
                                : manage ? <Button size="sm" onClick={() => void run(() => api.post(`/access/branches/${branch.id}/branding`))}>{t('ad.acc.createBranding')}</Button> : null}
                        </SettingRow>
                    </SettingsGroup>

                    <SettingsGroup title={t('ad.acc.staff')} description={t('ad.acc.staffHint')} actions={<span className="shrink-0 text-[13px] text-ink-3 tabular-nums">{t('br.staffCount', { n: picked.length })}</span>}>
                        {users.length > 10 ? <div className="px-4 py-3 sm:px-5"><input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('br.staffSearch')} aria-label={t('br.staffSearch')} className={cn(controlClass, 'h-9')} /></div> : null}
                        <ul className="grid max-h-[26rem] grid-cols-1 gap-x-6 gap-y-2 overflow-y-auto px-4 py-4 sm:grid-cols-2 sm:px-5">
                            {shown.map((u) => <li key={u.id}><Checkbox label={u.name} checked={picked.includes(u.id)} disabled={!manage} onChange={(e) => setPicked((p) => (e.target.checked ? [...p, u.id] : p.filter((x) => x !== u.id)))} /></li>)}
                            {shown.length === 0 ? <li className="text-sm text-ink-3">{t('ad.acc.noUsers')}</li> : null}
                        </ul>
                    </SettingsGroup>
                </div>
                {manage && dirty ? (
                    <StickyBar note={t('us.unsaved')}>
                        <Button onClick={() => setPicked(current)}>{t('ro.discard')}</Button>
                        <Button variant="primary" onClick={() => void run(() => api.put(`/access/branches/${branch.id}/staff`, { user_ids: picked }))} data-testid="branch-staff-save">{t('ad.save')}</Button>
                    </StickyBar>
                ) : null}
            </div>
            {editing ? <BranchForm branch={branch} priceLists={price_lists} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); reload(); }} /> : null}
        </AppLayout>
    );
}

function Fact({ label, value }: { label: string; value: ReactNode }) {
    return <SettingRow label={label}><p className="text-[14px] break-words text-ink-2 sm:text-end">{value || '-'}</p></SettingRow>;
}
