import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { History, Pencil, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, DateField, endpointLoader, FormAlert, MoneyInput, referrerLoader, testLoader, useApiForm, type AsyncOption } from '@/components/form';
import { MoneyTabs } from '@/components/finance/bits';
import { Badge, Button, Checkbox, Input, Select, Sheet, useToast } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { useMoney } from '@/lib/counter';
import type { Paginated } from '@/types/shared';
import type { CouponRow } from '@/types/counter';

const ONLY = ['coupons', 'filters', 'can'];
const DEFAULTS = { sort: '-created_at' };
const corporateLoader = endpointLoader<{ id: string; name: string; code?: string }>('/lab/corporate-clients/search', (r) => ({ value: r.id, label: r.name, description: r.code }));
const packageLoader = async (q: string, signal: AbortSignal): Promise<AsyncOption[]> => {
    const res = await api.get<{ data: Array<{ id: string; name: string; code: string }> }>('/lab/lookup/catalog', { q, kind: 'package', limit: 15 }, signal);
    return res.data.map((r) => ({ value: r.id, label: r.name, description: r.code }));
};

function couponStatus(c: CouponRow): 'active' | 'inactive' | 'expired' | 'upcoming' | 'exhausted' {
    const now = Date.now();
    if (!c.is_active) return 'inactive';
    if (c.valid_to && new Date(c.valid_to).getTime() < now) return 'expired';
    if (c.valid_from && new Date(c.valid_from).getTime() > now) return 'upcoming';
    if (c.max_redemptions !== null && Number(c.times_used) >= c.max_redemptions) return 'exhausted';
    return 'active';
}

export default function Coupons({ coupons, can }: { coupons: Paginated<CouponRow>; can: { manage: boolean } }) {
    const { t } = useI18n();
    const money = useMoney();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [editing, setEditing] = useState<CouponRow | 'new' | null>(null);
    const [usage, setUsage] = useState<CouponRow | null>(null);

    const filters: FilterDef[] = [
        { key: 'code', type: 'text', label: t('cn.coupon.code') },
        { key: 'name', type: 'text', label: t('cn.coupon.name') },
        { key: 'kind', type: 'select', label: t('cn.coupon.kind'), options: ['percent', 'flat', 'free_test', 'free_package'].map((k) => ({ value: k, label: t(`cn.coupon.k.${k}` as 'cn.coupon.k.percent') })) },
        { key: 'status', type: 'select', label: t('cn.col.status'), options: ['active', 'upcoming', 'expired', 'inactive', 'exhausted'].map((s) => ({ value: s, label: t(`cn.coupon.s.${s}` as 'cn.coupon.s.active') })) },
        { key: 'valid_on', type: 'text', label: t('cn.coupon.validOn'), placeholder: 'YYYY-MM-DD' },
        { key: 'value', type: 'numberRange', label: t('cn.coupon.value'), minKey: 'min_value', maxKey: 'max_value' },
        { key: 'referrer_id', type: 'async', label: t('cn.order.referrer'), loader: referrerLoader },
        { key: 'corporate_client_id', type: 'async', label: t('cn.order.corporate'), loader: corporateLoader },
    ];
    const valueText = (c: CouponRow) => (c.kind === 'percent' ? `${Number(c.value)}%` : c.kind === 'flat' ? money(c.value) : t(`cn.coupon.k.${c.kind}` as 'cn.coupon.k.free_test'));
    const columns: DataListColumn<CouponRow>[] = [
        { key: 'code', header: t('cn.coupon.code'), sortKey: 'code', required: true, card: 'title', cell: (c) => <span className="ltr-iso font-semibold">{c.code}</span>, value: (c) => c.code },
        { key: 'name', header: t('cn.coupon.name'), sortKey: 'name', card: 'subtitle', cell: (c) => c.name, value: (c) => c.name },
        { key: 'value', header: t('cn.coupon.value'), sortKey: 'value', cell: valueText, value: valueText },
        { key: 'valid', header: t('cn.coupon.valid'), sortKey: 'valid_to', show: 'xl', cell: (c) => (c.valid_from || c.valid_to ? `${c.valid_from ? formatDate(c.valid_from) : '…'} – ${c.valid_to ? formatDate(c.valid_to) : '…'}` : t('cn.coupon.always')), value: (c) => (c.valid_to ? formatDate(c.valid_to) : '') },
        { key: 'used', header: t('cn.coupon.used'), align: 'end', cell: (c) => `${c.times_used}${c.max_redemptions ? ` / ${c.max_redemptions}` : ''}`, value: (c) => `${c.times_used}${c.max_redemptions ? `/${c.max_redemptions}` : ''}` },
        { key: 'given', header: t('cn.coupon.given'), align: 'end', show: 'xl', cell: (c) => money(c.discount_given), value: (c) => c.discount_given },
        { key: 'status', header: t('cn.col.status'), card: 'badge', cell: (c) => { const s = couponStatus(c); return <Badge tone={s === 'active' ? 'success' : s === 'upcoming' ? 'accent' : 'neutral'} dot>{t(`cn.coupon.s.${s}` as 'cn.coupon.s.active')}</Badge>; }, value: (c) => couponStatus(c) },
    ];
    return (
        <AppLayout
            title={t('nav.i.coupons')}
            actions={can.manage ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')} data-testid="new-coupon">{t('cn.coupon.new')}</Button> : undefined}
        >
            <MoneyTabs area="coupons" />
            <DataList<CouponRow> id="coupons" title={t('nav.i.coupons')} list={list} rows={coupons.data} meta={coupons} rowKey={(c) => c.id} onRowClick={(c) => setUsage(c)}
                rowActions={(c) => [
                    { key: 'usage', label: t('cn.coupon.usage'), icon: <History className="size-4 text-ink-3" aria-hidden />, onClick: () => setUsage(c) },
                    { key: 'edit', label: t('cn.edit'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, onClick: () => setEditing(c), hidden: !can.manage },
                ]}
                quickKey="status" searchKey="code" searchPlaceholder={t('cn.coupon.searchPh')} filters={filters} columns={columns} emptyTitle={t('cn.coupon.empty')} />
            {editing ? <CouponSheet coupon={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => router.reload()} /> : null}
            {usage ? <UsageSheet coupon={usage} onClose={() => setUsage(null)} /> : null}
        </AppLayout>
    );
}

function CouponSheet({ coupon, onClose, onSaved }: { coupon: CouponRow | null; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm({
        code: coupon?.code ?? '', name: coupon?.name ?? '', kind: coupon?.kind ?? 'percent', value: coupon ? String(Number(coupon.value)) : '', max_discount_amount: coupon?.max_discount_amount ?? '',
        min_invoice_amount: coupon ? coupon.min_invoice_amount : '0.00', valid_from: coupon?.valid_from?.slice(0, 10) ?? '', valid_to: coupon?.valid_to?.slice(0, 10) ?? '',
        max_redemptions: coupon?.max_redemptions ? String(coupon.max_redemptions) : '', max_per_patient: coupon?.max_per_patient ? String(coupon.max_per_patient) : '', is_active: coupon?.is_active ?? true,
    });
    const [test, setTest] = useState<AsyncOption | null>(null);
    const [pkg, setPkg] = useState<AsyncOption | null>(null);
    const [referrer, setReferrer] = useState<AsyncOption | null>(null);
    const [corporate, setCorporate] = useState<AsyncOption | null>(null);
    const kind = form.data.kind;
    const save = async () => {
        const d = form.data;
        const body = {
            code: d.code.trim(), name: d.name.trim(), kind, value: kind === 'percent' || kind === 'flat' ? Number(d.value || 0) : 0,
            test_id: kind === 'free_test' ? (test?.value ?? coupon?.test_id ?? null) : null, package_id: kind === 'free_package' ? (pkg?.value ?? coupon?.package_id ?? null) : null,
            max_discount_amount: d.max_discount_amount ? Number(d.max_discount_amount) : null, min_invoice_amount: d.min_invoice_amount ? Number(d.min_invoice_amount) : 0,
            valid_from: d.valid_from || null, valid_to: d.valid_to || null, max_redemptions: d.max_redemptions ? Number(d.max_redemptions) : null, max_per_patient: d.max_per_patient ? Number(d.max_per_patient) : null,
            referrer_id: referrer?.value ?? coupon?.referrer_id ?? null, corporate_client_id: corporate?.value ?? coupon?.corporate_client_id ?? null, is_active: d.is_active,
        };
        try {
            if (coupon) await form.submit('PATCH', `/lab/coupons/${coupon.id}`, body);
            else await form.submit('POST', '/lab/coupons', body);
            toast.success(t('cn.coupon.saved'));
            onSaved();
            onClose();
        } catch {
            /* in form */
        }
    };
    return (
        <Sheet open onClose={onClose} title={coupon ? t('cn.coupon.edit') : t('cn.coupon.new')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="save-coupon">{t('common.save')}</Button></>}>
            <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                <Input label={t('cn.coupon.code')} dir="ltr" value={form.data.code} onChange={(e) => form.set('code', e.target.value.toUpperCase())} error={form.errors.code} required data-autofocus />
                <Input label={t('cn.coupon.name')} value={form.data.name} onChange={(e) => form.set('name', e.target.value)} error={form.errors.name} required />
                <Select label={t('cn.coupon.kind')} value={kind} onChange={(e) => form.set('kind', e.target.value as CouponRow['kind'])} options={['percent', 'flat', 'free_test', 'free_package'].map((k) => ({ value: k, label: t(`cn.coupon.k.${k}` as 'cn.coupon.k.percent') }))} />
                {kind === 'percent' || kind === 'flat' ? <Input label={kind === 'percent' ? t('cn.coupon.percent') : t('cn.coupon.flat')} inputMode="decimal" dir="ltr" value={form.data.value} onChange={(e) => form.set('value', e.target.value.replace(/[^\d.]/g, ''))} error={form.errors.value} required /> : null}
                {kind === 'free_test' ? <AsyncSelect label={t('cn.coupon.freeTest')} value={test} onChange={setTest} loader={testLoader} error={form.errors.test_id} required /> : null}
                {kind === 'free_package' ? <AsyncSelect label={t('cn.coupon.freePackage')} value={pkg} onChange={setPkg} loader={packageLoader} error={form.errors.package_id} required /> : null}
                <div className="grid grid-cols-2 gap-3">
                    <MoneyInput label={t('cn.coupon.maxDiscount')} value={form.data.max_discount_amount} onChange={(v) => form.set('max_discount_amount', v)} error={form.errors.max_discount_amount} />
                    <MoneyInput label={t('cn.coupon.minInvoice')} value={form.data.min_invoice_amount} onChange={(v) => form.set('min_invoice_amount', v)} error={form.errors.min_invoice_amount} />
                    <DateField label={t('cn.coupon.from')} value={form.data.valid_from} onChange={(v) => form.set('valid_from', v)} error={form.errors.valid_from} />
                    <DateField label={t('cn.coupon.to')} value={form.data.valid_to} onChange={(v) => form.set('valid_to', v)} error={form.errors.valid_to} />
                    <Input label={t('cn.coupon.maxRedemptions')} inputMode="numeric" value={form.data.max_redemptions} onChange={(e) => form.set('max_redemptions', e.target.value.replace(/\D/g, ''))} error={form.errors.max_redemptions} />
                    <Input label={t('cn.coupon.maxPerPatient')} inputMode="numeric" value={form.data.max_per_patient} onChange={(e) => form.set('max_per_patient', e.target.value.replace(/\D/g, ''))} error={form.errors.max_per_patient} />
                </div>
                <AsyncSelect label={t('cn.coupon.onlyReferrer')} value={referrer} onChange={setReferrer} loader={referrerLoader} minChars={1} hint={t('cn.coupon.restrictHint')} />
                <AsyncSelect label={t('cn.coupon.onlyCorporate')} value={corporate} onChange={setCorporate} loader={corporateLoader} minChars={1} />
                <Checkbox label={t('cn.coupon.active')} checked={form.data.is_active} onChange={(e) => form.set('is_active', e.target.checked)} />
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
            </form>
        </Sheet>
    );
}

interface Redemption { id: string; entry_type: string; amount: string; redeemed_at: string; invoice_no: string; invoice_id: string; patient_name: string | null; patient_mrn: string | null }

function UsageSheet({ coupon, onClose }: { coupon: CouponRow; onClose: () => void }) {
    const { t } = useI18n();
    const money = useMoney();
    const [rows, setRows] = useState<Redemption[] | null>(null);
    useEffect(() => {
        api.get<{ data: { redemptions: Redemption[] } }>(`/lab/coupons/${coupon.id}`).then((r) => setRows(r.data.redemptions)).catch(() => setRows([]));
    }, [coupon.id]);
    return (
        <Sheet open onClose={onClose} title={`${t('cn.coupon.usage')}: ${coupon.code}`} description={coupon.name}>
            {rows === null ? <p className="text-[14px] text-ink-3">{t('common.loading')}</p> : rows.length === 0 ? <p className="text-[14px] text-ink-3">{t('cn.coupon.noUsage')}</p> : (
                <ul className="flex flex-col gap-1.5" data-testid="redemptions">
                    {rows.map((r) => (
                        <li key={r.id} className="flex items-center justify-between gap-2 rounded-lg bg-surface-2 px-3 py-2 text-[14px]">
                            <span className="min-w-0"><span className="ltr-iso">{r.invoice_no}</span> · {r.patient_name}<span className="block text-xs text-ink-3">{formatDate(r.redeemed_at, true)}</span></span>
                            <span className={`tabular-nums ${r.entry_type === 'reverse' ? 'text-danger' : ''}`}>{r.entry_type === 'reverse' ? '-' : ''}{money(r.amount)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </Sheet>
    );
}
