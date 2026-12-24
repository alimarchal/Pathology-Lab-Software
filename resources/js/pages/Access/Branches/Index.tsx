import { useState, type FormEvent } from 'react';
import { router } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, useToast } from '@/components/ui';
import { useLocalList } from '@/lib/admin/localList';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { PlanUsage } from '@/types/access';

export interface BranchFull { id: string; code: string; name: string; phone: string | null; email: string | null; address: string | null; city: string | null; numbering_prefix: string | null; price_list_id: string | null; is_main: boolean; is_active: boolean; closed_at: string | null; staff_count?: number; branding_profile_id?: string | null }
interface Props { branches: BranchFull[]; price_lists: Array<{ id: string; name: string }>; plan: PlanUsage }

const SORTERS = { name: (b: BranchFull) => (b.is_main ? '' : b.name), code: (b: BranchFull) => b.code, city: (b: BranchFull) => b.city ?? '', staff: (b: BranchFull) => b.staff_count ?? 0 };
const match = (b: BranchFull, f: Record<string, string>) => `${b.name} ${b.code} ${b.city ?? ''}`.toLocaleLowerCase().includes((f.q ?? '').trim().toLocaleLowerCase()) && (!f.status || (f.status === 'closed') === (b.closed_at !== null));

export default function BranchesIndex({ branches, price_lists, plan }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [creating, setCreating] = useState(false);
    const { list, rows } = useLocalList(branches, { sort: 'name', match, sorters: SORTERS });
    const full = plan.branches.max !== null && plan.branches.used >= plan.branches.max;
    const filters: FilterDef[] = [
        { key: 'q', type: 'text', label: t('br.search') },
        { key: 'status', type: 'select', label: t('ad.status'), options: [{ value: 'open', label: t('ad.acc.open') }, { value: 'closed', label: t('ad.acc.closed') }] },
    ];
    const columns: DataListColumn<BranchFull>[] = [
        { key: 'name', header: t('ad.f.branch'), sortKey: 'name', required: true, card: 'title', value: (b) => b.name, cell: (b) => <span className="flex flex-wrap items-center gap-2 py-1"><span className="font-medium">{b.name}</span>{b.is_main ? <Badge tone="accent">{t('ad.acc.main')}</Badge> : null}</span> },
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', card: 'subtitle', cell: (b) => <span className="ltr-iso">{b.code}</span>, value: (b) => b.code },
        { key: 'city', header: t('ad.f.city'), sortKey: 'city', cell: (b) => b.city ?? '', value: (b) => b.city ?? '' },
        { key: 'phone', header: t('ad.f.phone'), show: 'lg', cell: (b) => <span className="ltr-iso">{b.phone ?? ''}</span>, value: (b) => b.phone ?? '' },
        { key: 'prefix', header: t('ad.acc.prefix'), defaultHidden: true, cell: (b) => <span className="ltr-iso">{b.numbering_prefix ?? ''}</span>, value: (b) => b.numbering_prefix ?? '' },
        { key: 'letterhead', header: t('ad.acc.brandingTitle'), defaultHidden: true, cell: (b) => (b.branding_profile_id ? t('ad.acc.ownBranding') : ''), value: (b) => (b.branding_profile_id ? t('ad.acc.ownBranding') : '') },
        { key: 'staff', header: t('ad.acc.staff'), sortKey: 'staff', align: 'end', cell: (b) => <span className="tabular-nums">{b.staff_count ?? 0}</span>, value: (b) => b.staff_count ?? 0 },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (b) => <Badge dot tone={b.closed_at ? 'warning' : 'success'}>{b.closed_at ? t('ad.acc.closed') : t('ad.acc.open')}</Badge>, value: (b) => (b.closed_at ? t('ad.acc.closed') : t('ad.acc.open')) },
    ];
    return (
        <SettingsLayout wide
            title={t('ad.settings.i.branches')}
            subtitle={plan.branches.max === null ? t('br.count', { n: plan.branches.used }) : t('ad.acc.planBranches', { used: plan.branches.used, max: plan.branches.max })}
            actions={can('branches.manage') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} disabled={full} title={full ? t('ad.acc.planFull') : undefined} onClick={() => setCreating(true)} data-testid="branch-new">{t('br.new')}</Button> : undefined}
        >
            <DataList<BranchFull>
                id="branches" title={t('ad.settings.i.branches')} list={list} rows={rows} meta={null} rowKey={(b) => b.id} filters={filters} columns={columns}
                searchKey="q" searchPlaceholder={t('br.search')} quickKey="status" rowHref={(b) => `/access/branches/${b.id}`} emptyTitle={t('br.none')}
                rowActions={(b) => [{ key: 'open', label: can('branches.manage') ? t('ad.edit') : t('us.open'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, href: `/access/branches/${b.id}` }]}
            />
            {creating ? <BranchForm priceLists={price_lists} onClose={() => setCreating(false)} onSaved={() => { setCreating(false); router.reload(); }} /> : null}
        </SettingsLayout>
    );
}

export function BranchForm({ branch, priceLists, onClose, onSaved }: { branch?: BranchFull; priceLists: Array<{ id: string; name: string }>; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ code: branch?.code ?? '', name: branch?.name ?? '', phone: branch?.phone ?? '', email: branch?.email ?? '', address: branch?.address ?? '', city: branch?.city ?? '', numbering_prefix: branch?.numbering_prefix ?? '', price_list_id: branch?.price_list_id ?? '' });
    const save = async (e?: FormEvent) => {
        e?.preventDefault();
        const nul = (v: unknown) => (v === '' ? null : v);
        try {
            await form.submit(branch ? 'PATCH' : 'POST', branch ? `/access/branches/${branch.id}` : '/access/branches', { phone: nul(form.data.phone), email: nul(form.data.email), address: nul(form.data.address), city: nul(form.data.city), numbering_prefix: nul(form.data.numbering_prefix), price_list_id: nul(form.data.price_list_id) });
            toast.success(t('ad.saved')); onSaved();
        } catch { /* in form */ }
    };
    const s = (k: string) => String(form.data[k] ?? '');
    return (
        <Sheet open onClose={onClose} title={branch ? branch.name : t('br.new')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="branch-save">{t('ad.save')}</Button></>}>
            <form onSubmit={(e) => void save(e)} className="flex flex-col gap-4" noValidate>
                <FormAlert message={form.formError} />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Input label={t('ad.f.name')} value={s('name')} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required data-autofocus />
                    <Input label={t('ad.f.code')} value={s('code')} onChange={(e) => form.set('code', e.target.value.toUpperCase())} error={form.errors.code} required />
                    <Input label={t('ad.f.phone')} dir="ltr" value={s('phone')} onChange={(e) => form.set('phone', e.target.value)} error={form.errors.phone} />
                    <Input label={t('ad.acc.email')} type="email" dir="ltr" value={s('email')} onChange={(e) => form.set('email', e.target.value)} error={form.errors.email} />
                </div>
                <Input label={t('ad.f.address')} value={s('address')} onChange={(e) => form.set('address', e.target.value)} error={form.errors.address} />
                <Input label={t('ad.f.city')} value={s('city')} onChange={(e) => form.set('city', e.target.value)} error={form.errors.city} />
                <Input label={t('ad.acc.prefix')} value={s('numbering_prefix')} onChange={(e) => form.set('numbering_prefix', e.target.value.toUpperCase())} error={form.errors.numbering_prefix} hint={t('ad.acc.prefixHint')} />
                <Select label={t('ad.acc.priceList')} value={s('price_list_id')} onChange={(e) => form.set('price_list_id', e.target.value)} error={form.errors.price_list_id} hint={t('ad.acc.priceListHint')} options={[{ value: '', label: t('ad.acc.companyPrices') }, ...priceLists.map((p) => ({ value: p.id, label: p.name }))]} />
                <button type="submit" hidden />
            </form>
        </Sheet>
    );
}
