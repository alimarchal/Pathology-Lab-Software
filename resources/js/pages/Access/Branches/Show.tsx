import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, DoorClosed, DoorOpen, Paintbrush } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Checkbox, useToast } from '@/components/ui';
import { Section } from '@/components/admin/kit';
import { api, HttpError } from '@/lib/http';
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
    const [editing, setEditing] = useState(false);
    const [picked, setPicked] = useState<string[]>(staff.map((s) => s.id));
    const [err, setErr] = useState<string | null>(null);
    const reload = () => router.reload();
    const run = async (fn: () => Promise<unknown>) => { setErr(null); try { await fn(); toast.success(t('ad.saved')); reload(); } catch (e) { setErr(e instanceof HttpError ? e.message : t('common.error')); } };
    const toggleOpen = async () => {
        if (!branch.closed_at) { const r = await confirm({ title: t('ad.acc.closeTitle'), description: t('ad.acc.closeBody'), confirmLabel: t('ad.acc.close'), danger: true }); if (!r.confirmed) return; }
        await run(() => api.post(`/access/branches/${branch.id}/${branch.closed_at ? 'reopen' : 'close'}`));
    };
    const dirty = JSON.stringify([...picked].sort()) !== JSON.stringify(staff.map((s) => s.id).sort());
    return (
        <AppLayout title={branch.name} wide actions={<Link href="/access/branches" className="inline-flex h-9 items-center gap-1.5 rounded-[10px] px-3 text-sm text-ink-2 hover:bg-hover"><ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('ad.back')}</Link>}>
            <div className="mx-auto flex max-w-4xl flex-col gap-5">
                <FormAlert message={err} />
                <Section title={t('ad.acc.details')} action={manage ? <div className="flex flex-wrap gap-2"><Button onClick={() => setEditing(true)} data-testid="branch-edit">{t('ad.edit')}</Button>{!branch.is_main ? <Button variant={branch.closed_at ? 'secondary' : 'danger'} icon={branch.closed_at ? <DoorOpen className="size-4" aria-hidden /> : <DoorClosed className="size-4" aria-hidden />} onClick={() => void toggleOpen()}>{branch.closed_at ? t('ad.acc.reopen') : t('ad.acc.close')}</Button> : null}</div> : undefined}>
                    <dl className="grid grid-cols-1 gap-x-8 gap-y-3 text-sm sm:grid-cols-2">
                        <Item label={t('ad.f.code')} value={branch.code} /><Item label={t('ad.status')} value={<>{branch.is_main ? <Badge tone="accent">{t('ad.acc.main')}</Badge> : null} {branch.closed_at ? <Badge tone="warning">{t('ad.acc.closedOn', { d: formatDate(branch.closed_at) })}</Badge> : <Badge tone="success">{t('ad.acc.open')}</Badge>}</>} />
                        <Item label={t('ad.f.phone')} value={branch.phone} /><Item label={t('ad.acc.email')} value={branch.email} />
                        <Item label={t('ad.f.address')} value={[branch.address, branch.city].filter(Boolean).join(', ')} /><Item label={t('ad.acc.prefix')} value={branch.numbering_prefix} />
                        <Item label={t('ad.acc.priceList')} value={price_lists.find((p) => p.id === branch.price_list_id)?.name ?? t('ad.acc.companyPrices')} />
                    </dl>
                </Section>
                <Section title={t('ad.acc.brandingTitle')} hint={t('ad.acc.brandingHint')}>
                    {branding_override ? (
                        <p className="flex flex-wrap items-center gap-3 text-sm text-ink-2"><Badge tone="accent">{t('ad.acc.ownBranding')}</Badge>{branding_override.name}{can('branding.view') ? <Link className="text-accent hover:underline" href="/branding">{t('ad.acc.openDesigner')}</Link> : null}</p>
                    ) : manage ? <Button icon={<Paintbrush className="size-4" aria-hidden />} onClick={() => void run(() => api.post(`/access/branches/${branch.id}/branding`))}>{t('ad.acc.createBranding')}</Button> : <p className="text-sm text-ink-3">{t('ad.acc.sharedBranding')}</p>}
                </Section>
                <Section title={t('ad.acc.staff')} hint={t('ad.acc.staffHint')} action={manage ? <Button variant="primary" disabled={!dirty} onClick={() => void run(() => api.put(`/access/branches/${branch.id}/staff`, { user_ids: picked }))} data-testid="branch-staff-save">{t('ad.save')}</Button> : undefined}>
                    <ul className="grid grid-cols-[repeat(auto-fill,minmax(16rem,1fr))] gap-x-4 gap-y-1.5">
                        {users.map((u) => <li key={u.id}><Checkbox label={`${u.name}`} hint={undefined} checked={picked.includes(u.id)} disabled={!manage} onChange={(e) => setPicked((p) => (e.target.checked ? [...p, u.id] : p.filter((x) => x !== u.id)))} /></li>)}
                    </ul>
                </Section>
            </div>
            {editing ? <BranchForm branch={branch} priceLists={price_lists} onClose={() => setEditing(false)} onSaved={() => { setEditing(false); reload(); }} /> : null}
        </AppLayout>
    );
}

function Item({ label, value }: { label: string; value: React.ReactNode }) {
    return <div><dt className="text-[13px] text-ink-3">{label}</dt><dd className="font-medium text-ink">{value || <span className="text-ink-3">-</span>}</dd></div>;
}
