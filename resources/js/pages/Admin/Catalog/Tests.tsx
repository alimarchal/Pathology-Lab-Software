import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { ListChecks, Pencil, Plus, Power, Tag } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Sheet, controlClass, useToast, SelectBox } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { SpecField, type FieldSpec } from '@/components/admin/kit';
import { A, trimNumber, useLookup, type Envelope } from '@/lib/admin/api';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { useMoney } from '@/lib/counter';
import type { TestRow } from '@/types/admin';

const KINDS = ['lab', 'imaging', 'narrative'] as const;

export default function Tests() {
    const { t } = useI18n();
    const { can } = usePermission();
    const money = useMoney();
    const toast = useToast();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<TestRow>(`${A}/catalog/tests`, { defaults });
    const departments = useLookup('departments');
    const sampleTypes = useLookup('sample-types');
    const categories = useLookup('categories');
    const [creating, setCreating] = useState(false);

    const filters: FilterDef[] = [
        { key: 'department_id', type: 'select', label: t('ad.f.department'), options: departments.rows.map((d) => ({ value: d.id, label: d.name })) },
        { key: 'category_id', type: 'select', label: t('ad.f.category'), options: categories.rows.map((d) => ({ value: d.id, label: d.name })) },
        { key: 'kind', type: 'select', label: t('ad.f.testKind'), options: KINDS.map((k) => ({ value: k, label: t(`ad.tkind.${k}` as MessageKey) })) },
        { key: 'sample_type_id', type: 'select', label: t('ad.f.sampleType'), options: sampleTypes.rows.map((d) => ({ value: d.id, label: d.name })) },
        { key: 'price', type: 'numberRange', label: t('ad.f.price'), minKey: 'price_min', maxKey: 'price_max' },
        { key: 'tat_max', type: 'text', label: t('ad.f.tatMax') },
        { key: 'needs_review', type: 'boolean', label: t('ad.f.needsReview') },
        { key: 'unpriced', type: 'boolean', label: t('ad.f.unpriced') },
        { key: 'range_needed', type: 'boolean', label: t('rng.filterNeeded') },
        { key: 'is_outsourced', type: 'boolean', label: t('ad.f.outsourced') },
        { key: 'fasting_required', type: 'boolean', label: t('ad.f.fasting') },
        { key: 'is_active', type: 'select', label: t('ad.status'), options: [{ value: '1', label: t('ad.active') }, { value: '0', label: t('ad.inactive') }] },
    ];
    const setActive = async (r: TestRow) => {
        try {
            await api.patch(`${A}/catalog/tests/${r.id}`, { is_active: !r.is_active });
            toast.success(t('ad.saved'));
            list.reload();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : t('common.error'));
        }
    };
    const columns: DataListColumn<TestRow>[] = [
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => <bdi className="font-medium">{r.name}</bdi>, value: (r) => r.name },
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso">{r.code}</span>, value: (r) => r.code },
        { key: 'department', header: t('ad.f.department'), show: 'lg', cell: (r) => r.department ?? '', value: (r) => r.department ?? '' },
        { key: 'kind', header: t('ad.f.testKind'), defaultHidden: true, cell: (r) => t(`ad.tkind.${r.kind}` as MessageKey), value: (r) => r.kind },
        { key: 'sample', header: t('ad.f.sampleType'), defaultHidden: true, cell: (r) => r.sample_type ?? '', value: (r) => r.sample_type ?? '' },
        { key: 'params', header: t('ad.f.params'), align: 'end', defaultHidden: true, cell: (r) => r.parameters_count ?? 0, value: (r) => r.parameters_count ?? 0 },
        { key: 'tat', header: t('ad.f.tat'), sortKey: 'tat_hours', align: 'end', show: 'lg', cell: (r) => <span className="ltr-iso">{r.tat_hours} h</span>, value: (r) => r.tat_hours },
        { key: 'price', header: t('ad.f.price'), sortKey: 'base_price', align: 'end', cell: (r) => <span className="whitespace-nowrap">{Number(r.base_price) > 0 ? money(r.base_price) : <span className="text-warning">{t('ad.noPrice')}</span>}</span>, value: (r) => trimNumber(r.base_price) },
        {
            key: 'ranges', header: t('rng.col.ranges'), show: 'lg',
            cell: (r) => <span className="whitespace-nowrap text-warning">{r.range_needed_count ? t('rng.neededN', { n: r.range_needed_count }) : r.review_count ? t('ad.review.n', { n: r.review_count }) : ''}</span>,
            value: (r) => (r.range_needed_count ? t('rng.neededN', { n: r.range_needed_count }) : r.review_count ? t('ad.review.n', { n: r.review_count }) : ''),
        },
        { key: 'state', header: t('ad.status'), card: 'badge', cell: (r) => <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? t('ad.active') : t('ad.inactive')}</Badge>, value: (r) => (r.is_active ? t('ad.active') : t('ad.inactive')) },
    ];
    const icon = 'size-4 text-ink-3';
    return (
        <SettingsLayout wide title={t('ad.settings.i.tests')} actions={can('tests.create') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCreating(true)} data-testid="test-new">{t('ad.new', { what: t('ad.n.test') })}</Button> : undefined}>
            <CatalogNav />
            <DataList<TestRow>
                id="catalog-tests" title={t('ad.cat.tests')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="search" searchPlaceholder={t('ad.cat.search')} quickKey="is_active" toolbar={
                    <SelectBox
                        aria-label={t('ad.f.department')} value={list.query.filters.department_id ?? ''} data-testid="tests-department" className={`${controlClass} !h-9 !w-auto max-w-36 sm:max-w-52`}
                        onChange={(e) => { const next = { ...list.query.filters }; if (e.target.value) next.department_id = e.target.value; else delete next.department_id; list.setFilters(next); }}
                    >
                        <option value="">{t('rng.allDepts')}</option>
                        {departments.rows.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}
                    </SelectBox>
                }
                rowHref={(r) => `/catalog/tests/${r.id}`}
                rowActions={(r) => [
                    { key: 'open', label: t('ad.test.details'), icon: <Pencil className={icon} aria-hidden />, href: `/catalog/tests/${r.id}` },
                    { key: 'params', label: t('rng.tab.params'), icon: <ListChecks className={icon} aria-hidden />, href: `/catalog/tests/${r.id}?tab=parameters`, hidden: r.kind !== 'lab' },
                    { key: 'prices', label: t('ad.test.prices'), icon: <Tag className={icon} aria-hidden />, href: `/catalog/tests/${r.id}?tab=prices` },
                    { key: 'active', label: r.is_active ? t('rng.deactivate') : t('rng.activate'), icon: <Power className={icon} aria-hidden />, onClick: () => void setActive(r), hidden: !can('tests.update') },
                ]}
                emptyTitle={t('ad.cat.empty')} emptyDescription={t('ad.cat.emptyHint')}
            />
            {creating ? <NewTest onClose={() => setCreating(false)} /> : null}
        </SettingsLayout>
    );
}

function NewTest({ onClose }: { onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ code: '', name: '', department_id: null, kind: 'lab', sample_type_id: null, tat_hours: '24', base_price: '' });
    const specs: FieldSpec[] = [
        { key: 'code', label: t('ad.f.code'), type: 'text', required: true, upper: true },
        { key: 'name', label: t('ad.f.name'), type: 'text', required: true },
        { key: 'department_id', label: t('ad.f.department'), type: 'lookup', lookup: 'departments', required: true },
        { key: 'kind', label: t('ad.f.testKind'), type: 'select', options: KINDS.map((k) => ({ value: k, label: t(`ad.tkind.${k}` as MessageKey) })), hint: t('ad.f.testKindHint') },
        { key: 'sample_type_id', label: t('ad.f.sampleType'), type: 'lookup', lookup: 'sample-types' },
        { key: 'tat_hours', label: t('ad.f.tatHours'), type: 'number', step: '1' },
        { key: 'base_price', label: t('ad.f.price'), type: 'money', hint: t('ad.f.priceHint') },
    ];
    const save = async () => {
        try {
            const r = await form.submit<Envelope<{ id: string }>>('POST', `${A}/catalog/tests`, { base_price: form.data.base_price === '' ? 0 : form.data.base_price, tat_hours: Number(form.data.tat_hours) || 24 });
            toast.success(t('ad.saved'));
            router.visit(`/catalog/tests/${r.data.id}`);
        } catch {
            /* shown in form */
        }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.new', { what: t('ad.n.test') })} description={t('ad.cat.newHint')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="test-create">{t('ad.createContinue')}</Button></>}>
            <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                {specs.map((s) => <SpecField key={s.key} spec={s} value={form.data[s.key]} onChange={(v) => form.set(s.key, v)} error={form.errors[s.key]} />)}
                <button type="submit" className="sr-only" tabIndex={-1}>{t('common.save')}</button>
            </form>
        </Sheet>
    );
}
