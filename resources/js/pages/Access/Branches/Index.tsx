import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Building2, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { PlanUsage } from '@/types/access';

export interface BranchFull { id: string; code: string; name: string; phone: string | null; email: string | null; address: string | null; city: string | null; numbering_prefix: string | null; price_list_id: string | null; is_main: boolean; is_active: boolean; closed_at: string | null; staff_count?: number; branding_profile_id?: string | null }
interface Props { branches: BranchFull[]; price_lists: Array<{ id: string; name: string }>; plan: PlanUsage }

export default function BranchesIndex({ branches, price_lists, plan }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [creating, setCreating] = useState(false);
    const full = plan.branches.max !== null && plan.branches.used >= plan.branches.max;
    return (
        <AppLayout title={t('ad.settings.i.branches')} wide actions={can('branches.manage') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} disabled={full} title={full ? t('ad.acc.planFull') : undefined} onClick={() => setCreating(true)} data-testid="branch-new">{t('ad.new', { what: t('ad.acc.branch') })}</Button> : undefined}>
            <p className="mb-4 text-[13px] text-ink-3">{t('ad.acc.planBranches', { used: plan.branches.used, max: plan.branches.max ?? t('ad.acc.unlimited') })}</p>
            <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                {branches.map((b) => (
                    <li key={b.id}>
                        <Link href={`/access/branches/${b.id}`} className="flex h-full flex-col gap-2 rounded-2xl bg-surface p-4 shadow-sm transition hover:shadow-md">
                            <span className="flex items-start justify-between gap-2"><span className="flex min-w-0 items-center gap-2"><Building2 className="size-5 shrink-0 text-ink-3" aria-hidden /><span className="truncate text-[15px] font-semibold text-ink">{b.name}</span></span>
                                <span className="flex gap-1">{b.is_main ? <Badge tone="accent">{t('ad.acc.main')}</Badge> : null}{b.closed_at ? <Badge tone="warning">{t('ad.acc.closed')}</Badge> : <Badge tone="success">{t('ad.acc.open')}</Badge>}</span></span>
                            <span className="text-[13px] text-ink-3"><span className="ltr-iso">{b.code}</span>{b.city ? ` · ${b.city}` : ''}{b.numbering_prefix ? ` · ${t('ad.acc.prefix')} ${b.numbering_prefix}` : ''}</span>
                            <span className="text-[13px] text-ink-2">{t('ad.acc.nStaff', { n: b.staff_count ?? 0 })}{b.branding_profile_id ? ` · ${t('ad.acc.ownBranding')}` : ''}</span>
                        </Link>
                    </li>
                ))}
            </ul>
            {creating ? <BranchForm priceLists={price_lists} onClose={() => setCreating(false)} onSaved={() => { setCreating(false); router.reload(); }} /> : null}
        </AppLayout>
    );
}

export function BranchForm({ branch, priceLists, onClose, onSaved }: { branch?: BranchFull; priceLists: Array<{ id: string; name: string }>; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ code: branch?.code ?? '', name: branch?.name ?? '', phone: branch?.phone ?? '', email: branch?.email ?? '', address: branch?.address ?? '', city: branch?.city ?? '', numbering_prefix: branch?.numbering_prefix ?? '', price_list_id: branch?.price_list_id ?? '' });
    const save = async () => {
        const nul = (v: unknown) => (v === '' ? null : v);
        try {
            await form.submit(branch ? 'PATCH' : 'POST', branch ? `/access/branches/${branch.id}` : '/access/branches', { phone: nul(form.data.phone), email: nul(form.data.email), address: nul(form.data.address), city: nul(form.data.city), numbering_prefix: nul(form.data.numbering_prefix), price_list_id: nul(form.data.price_list_id) });
            toast.success(t('ad.saved')); onSaved();
        } catch { /* in form */ }
    };
    const s = (k: string) => String(form.data[k] ?? '');
    return (
        <Sheet open onClose={onClose} title={branch ? branch.name : t('ad.new', { what: t('ad.acc.branch') })} placement="right" footer={<Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="branch-save">{t('ad.save')}</Button>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Input label={t('ad.f.code')} value={s('code')} onChange={(e) => form.set('code', e.target.value.toUpperCase())} error={form.errors.code} required />
                    <Input label={t('ad.f.name')} value={s('name')} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required />
                    <Input label={t('ad.f.phone')} value={s('phone')} onChange={(e) => form.set('phone', e.target.value)} error={form.errors.phone} />
                    <Input label={t('ad.acc.email')} type="email" value={s('email')} onChange={(e) => form.set('email', e.target.value)} error={form.errors.email} />
                    <Input label={t('ad.f.city')} value={s('city')} onChange={(e) => form.set('city', e.target.value)} error={form.errors.city} />
                    <Input label={t('ad.acc.prefix')} value={s('numbering_prefix')} onChange={(e) => form.set('numbering_prefix', e.target.value.toUpperCase())} error={form.errors.numbering_prefix} hint={t('ad.acc.prefixHint')} />
                </div>
                <Input label={t('ad.f.address')} value={s('address')} onChange={(e) => form.set('address', e.target.value)} error={form.errors.address} />
                <Select label={t('ad.acc.priceList')} value={s('price_list_id')} onChange={(e) => form.set('price_list_id', e.target.value)} error={form.errors.price_list_id} hint={t('ad.acc.priceListHint')} options={[{ value: '', label: t('ad.acc.companyPrices') }, ...priceLists.map((p) => ({ value: p.id, label: p.name }))]} />
            </div>
        </Sheet>
    );
}
