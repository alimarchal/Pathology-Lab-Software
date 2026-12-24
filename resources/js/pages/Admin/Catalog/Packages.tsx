import { useEffect, useMemo, useState } from 'react';
import { Plus, Trash2, X } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { AsyncSelect, FormAlert, MoneyInput, useApiForm, useConfirm } from '@/components/form';
import { Badge, Button, Input, Sheet, Textarea, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { ToggleRow } from '@/components/admin/kit';
import { A, adminTestLoader, trimNumber } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { useMoney } from '@/lib/counter';

interface Pkg { id: string; code: string; name: string; description: string | null; price: string; is_active: boolean; items_count: number }
interface PkgTest { test_id: string; code: string; name: string; base_price: string }

export default function Packages() {
    const { t } = useI18n();
    const { can } = usePermission();
    const money = useMoney();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<Pkg>(`${A}/catalog/packages`, { defaults });
    const [editing, setEditing] = useState<Pkg | 'new' | null>(null);
    const filters: FilterDef[] = [
        { key: 'price', type: 'numberRange', label: t('ad.f.price'), minKey: 'price_min', maxKey: 'price_max' },
        { key: 'is_active', type: 'select', label: t('ad.status'), options: [{ value: '1', label: t('ad.active') }, { value: '0', label: t('ad.inactive') }] },
    ];
    const columns: DataListColumn<Pkg>[] = [
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso font-medium">{r.code}</span>, value: (r) => r.code },
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => <bdi>{r.name}</bdi>, value: (r) => r.name },
        { key: 'n', header: t('ad.pkg.tests'), align: 'end', cell: (r) => r.items_count, value: (r) => r.items_count },
        { key: 'price', header: t('ad.f.price'), sortKey: 'price', align: 'end', cell: (r) => (Number(r.price) > 0 ? money(r.price) : <span className="text-warning">{t('qa.price.needed')}</span>), value: (r) => trimNumber(r.price) },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? t('ad.active') : t('ad.inactive')}</Badge>, value: (r) => (r.is_active ? t('ad.active') : t('ad.inactive')) },
    ];
    return (
        <SettingsLayout wide title={t('ad.settings.i.packages')} actions={can('packages.create') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')} data-testid="pkg-new">{t('ad.new', { what: t('ad.n.package') })}</Button> : undefined}>
            <CatalogNav />
            <DataList<Pkg>
                id="catalog-packages" title={t('ad.settings.i.packages')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="search" onRowClick={(r) => setEditing(r)} emptyTitle={t('ad.pkg.empty')} emptyDescription={t('ad.pkg.emptyHint')}
            />
            {editing ? <PackageSheet key={editing === 'new' ? 'new' : editing.id} pkg={editing === 'new' ? null : editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); list.reload(); }} /> : null}
        </SettingsLayout>
    );
}

function PackageSheet({ pkg, onClose, onSaved }: { pkg: Pkg | null; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const money = useMoney();
    const form = useApiForm<Record<string, unknown>>({ code: pkg?.code ?? '', name: pkg?.name ?? '', description: pkg?.description ?? '', price: pkg ? String(Number(pkg.price)) : '', is_active: pkg?.is_active ?? true });
    const [tests, setTests] = useState<PkgTest[]>([]);
    const [loading, setLoading] = useState(Boolean(pkg));
    const readOnly = pkg ? !can('packages.update') : false;
    useEffect(() => {
        if (!pkg) return;
        void api.get<{ data: { tests: PkgTest[] } }>(`${A}/catalog/packages/${pkg.id}`).then((r) => setTests(r.data.tests)).finally(() => setLoading(false));
    }, [pkg]);
    const total = tests.reduce((n, x) => n + Number(x.base_price), 0);
    const save = async () => {
        try {
            await form.submit(pkg ? 'PATCH' : 'POST', pkg ? `${A}/catalog/packages/${pkg.id}` : `${A}/catalog/packages`, { price: form.data.price === '' ? 0 : Number(form.data.price), description: form.data.description || null, test_ids: tests.map((x) => x.test_id) });
            toast.success(t('ad.saved'));
            onSaved();
        } catch {
            /* in form */
        }
    };
    const remove = async () => {
        if (!pkg) return;
        const c = await confirm({ title: t('ad.delete.title', { what: t('ad.n.package') }), description: t('ad.delete.body'), danger: true, confirmLabel: t('ad.delete') });
        if (!c.confirmed) return;
        try {
            await api.delete(`${A}/catalog/packages/${pkg.id}`);
            onSaved();
        } catch (e) {
            toast.error(e instanceof HttpError && e.reason === 'in_use' ? t('ad.inUse') : e instanceof Error ? e.message : t('common.error'));
        }
    };
    return (
        <Sheet open onClose={onClose} title={pkg ? pkg.name : t('ad.new', { what: t('ad.n.package') })} footer={<>
            {pkg && can('packages.delete') ? <Button variant="ghost" className="me-auto text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void remove()}>{t('ad.delete')}</Button> : null}
            <Button onClick={onClose}>{t('common.cancel')}</Button>{readOnly ? null : <Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="pkg-save">{t('common.save')}</Button>}</>}>
            <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                <div className="grid grid-cols-2 gap-4">
                    <Input label={t('ad.f.code')} required className="uppercase" value={String(form.data.code)} disabled={readOnly || Boolean(pkg)} error={form.errors.code} onChange={(e) => form.set('code', e.target.value.toUpperCase())} />
                    <MoneyInput label={t('ad.pkg.price')} value={String(form.data.price)} disabled={readOnly} error={form.errors.price} onChange={(v) => form.set('price', v)} />
                </div>
                <Input label={t('ad.f.name')} required value={String(form.data.name)} disabled={readOnly} error={form.errors.name} onChange={(e) => form.set('name', e.target.value)} />
                <Textarea label={t('ad.f.description')} value={String(form.data.description ?? '')} disabled={readOnly} onChange={(e) => form.set('description', e.target.value)} />
                <div>
                    <h3 className="mb-2 text-[14px] font-semibold text-ink">{t('ad.pkg.included')}</h3>
                    {form.errors.test_ids ? <p role="alert" className="mb-2 text-xs text-danger">{form.errors.test_ids}</p> : null}
                    {loading ? <p className="text-[13px] text-ink-3">{t('common.loading')}</p> : (
                        <ul className="mb-3 divide-y divide-line">
                            {tests.map((x) => (
                                <li key={x.test_id} className="flex items-center justify-between gap-3 py-1.5 text-sm">
                                    <span className="min-w-0 truncate"><span className="ltr-iso text-ink-3">{x.code}</span> {x.name}</span>
                                    <span className="flex items-center gap-2"><span className="tabular-nums text-ink-2">{money(x.base_price)}</span>
                                        {readOnly ? null : <button type="button" aria-label={t('ad.removeNamed', { name: x.name })} className="grid size-7 place-items-center rounded-md text-ink-3 hover:bg-hover" onClick={() => setTests(tests.filter((y) => y.test_id !== x.test_id))}><X className="size-4" aria-hidden /></button>}</span>
                                </li>
                            ))}
                            {tests.length === 0 ? <li className="text-[13px] text-ink-3">{t('ad.pkg.noTests')}</li> : null}
                        </ul>
                    )}
                    {readOnly ? null : <AsyncSelect label={t('ad.pkg.addTest')} value={null} loader={adminTestLoader} minChars={1} onChange={(o) => { if (o && !tests.some((x) => x.test_id === o.value)) setTests([...tests, { test_id: o.value, code: o.description ?? '', name: o.label, base_price: '0' }]); }} />}
                    <p className="mt-2 text-[13px] text-ink-3">{t('ad.pkg.separately', { amount: money(total) })}</p>
                </div>
                <ToggleRow label={t('ad.active')} checked={Boolean(form.data.is_active)} disabled={readOnly} onChange={(v) => form.set('is_active', v)} />
                <button type="submit" className="sr-only" tabIndex={-1}>{t('common.save')}</button>
            </form>
        </Sheet>
    );
}
