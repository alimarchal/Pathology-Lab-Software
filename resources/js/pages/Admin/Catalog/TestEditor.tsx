import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeft, Plus, Trash2, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, MoneyInput, useConfirm } from '@/components/form';
import { Badge, Button, Input, Select, Skeleton, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { Section, SpecField, StickyBar, ToggleRow, useUnsavedGuard, type FieldSpec } from '@/components/admin/kit';
import { ParameterCard } from '@/components/admin/test/ParameterCard';
import { A, useLookup } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { TestDetail } from '@/types/admin';

type Draft = {
    name: string; code: string; short_name: string; kind: string; department_id: string | null; category_id: string | null; sample_type_id: string | null; container_id: string | null; method_id: string | null;
    narrative_template_id: string | null; applicable_sex: string; sample_volume_ml: string; tat_hours: string; fasting_required: boolean; preparation: string; repeat_warning_days: string; base_price: string; is_outsourced: boolean; is_confidential: boolean; is_active: boolean;
};
const toDraft = (t: TestDetail): Draft => ({
    name: t.name, code: t.code, short_name: t.short_name ?? '', kind: t.kind, department_id: t.department_id, category_id: t.category_id, sample_type_id: t.sample_type_id, container_id: t.container_id, method_id: t.method_id,
    narrative_template_id: t.narrative_template_id, applicable_sex: t.applicable_sex, sample_volume_ml: t.sample_volume_ml ?? '', tat_hours: String(t.tat_hours), fasting_required: t.fasting_required, preparation: t.preparation ?? '', repeat_warning_days: t.repeat_warning_days === null || t.repeat_warning_days === undefined ? '' : String(t.repeat_warning_days),
    base_price: String(Number(t.base_price)), is_outsourced: t.is_outsourced, is_confidential: Boolean((t as { is_confidential?: boolean }).is_confidential), is_active: t.is_active,
});
interface Cons { item_id: string; name: string; quantity_per_test: string }

export default function TestEditor({ testId }: { testId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const confirm = useConfirm();
    const canEdit = can('tests.update');
    const [test, setTest] = useState<TestDetail | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [prices, setPrices] = useState<Record<string, string>>({});
    const [aliases, setAliases] = useState<string[]>([]);
    const [alias, setAlias] = useState('');
    const [cons, setCons] = useState<Cons[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [open, setOpen] = useState<string | null>(null);
    const lists = useLookup('price-lists');
    const items = useLookup('items');

    const load = useCallback(async () => {
        try {
            const r = await api.get<{ data: TestDetail }>(`${A}/catalog/tests/${testId}`);
            setTest(r.data);
            setDraft(toDraft(r.data));
            setPrices(Object.fromEntries(r.data.prices.map((p) => [p.price_list_id, String(Number(p.price))])));
            setAliases(r.data.aliases);
            setCons(r.data.consumables.map((c) => ({ item_id: c.item_id, name: '', quantity_per_test: String(Number(c.quantity_per_test)) })));
        } catch (e) {
            setLoadError(e instanceof Error ? e.message : t('common.error'));
        }
    }, [testId, t]);
    useEffect(() => { void load(); }, [load]);

    const reloadParams = useCallback(async () => {
        const r = await api.get<{ data: TestDetail }>(`${A}/catalog/tests/${testId}`);
        setTest((cur) => (cur ? { ...cur, parameters: r.data.parameters } : r.data));
    }, [testId]);

    const dirty = useMemo(() => {
        if (!test || !draft) return false;
        const basePrices = Object.fromEntries(test.prices.map((p) => [p.price_list_id, String(Number(p.price))]));
        const baseCons = test.consumables.map((c) => `${c.item_id}:${Number(c.quantity_per_test)}`).join('|');
        return JSON.stringify(draft) !== JSON.stringify(toDraft(test)) || JSON.stringify(prices) !== JSON.stringify(basePrices) || aliases.join('|') !== test.aliases.join('|') || cons.map((c) => `${c.item_id}:${Number(c.quantity_per_test)}`).join('|') !== baseCons;
    }, [test, draft, prices, aliases, cons]);
    useUnsavedGuard(dirty);

    if (loadError) return <AppLayout title={t('ad.settings.i.tests')}><FormAlert message={loadError} /></AppLayout>;
    if (!test || !draft) return <AppLayout title={t('ad.settings.i.tests')} wide><CatalogNav /><Skeleton className="h-96 w-full" /></AppLayout>;

    const set = <K extends keyof Draft>(k: K, v: Draft[K]) => { setDraft((d) => (d ? { ...d, [k]: v } : d)); setErrors((e) => { const { [k as string]: _x, ...r } = e; return r; }); };
    const spec = (key: keyof Draft, label: string, type: FieldSpec['type'], extra: Partial<FieldSpec> = {}) => (
        <SpecField spec={{ key, label, type, ...extra }} value={draft[key]} onChange={(v) => set(key, v as never)} error={errors[key]} disabled={!canEdit} />
    );

    const save = async () => {
        setSaving(true);
        setErrors({});
        setFormError(null);
        try {
            const body = { ...draft, tat_hours: Number(draft.tat_hours) || 24, base_price: draft.base_price === '' ? 0 : Number(draft.base_price), sample_volume_ml: draft.sample_volume_ml === '' ? null : Number(draft.sample_volume_ml), short_name: draft.short_name || null, preparation: draft.preparation || null, repeat_warning_days: draft.repeat_warning_days === '' ? null : Number(draft.repeat_warning_days) };
            await api.patch(`${A}/catalog/tests/${testId}`, body);
            const priceRows = Object.entries(prices).map(([price_list_id, price]) => ({ price_list_id, price: price === '' ? null : Number(price) }));
            const removed = test.prices.filter((p) => !(p.price_list_id in prices)).map((p) => ({ price_list_id: p.price_list_id, price: null }));
            if (can('price_lists.manage')) await api.put(`${A}/catalog/tests/${testId}/prices`, { prices: [...priceRows, ...removed] });
            if (aliases.join('|') !== test.aliases.join('|')) await api.put(`${A}/catalog/tests/${testId}/aliases`, { aliases });
            await api.put(`${A}/catalog/tests/${testId}/consumables`, { items: cons.filter((c) => c.item_id).map((c) => ({ item_id: c.item_id, quantity_per_test: Number(c.quantity_per_test) })) });
            toast.success(t('ad.saved'));
            await load();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) {
                setErrors(e.firstErrors);
                setFormError(Object.keys(e.firstErrors).length ? t('ad.fixErrors') : e.message);
            } else setFormError(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setSaving(false);
        }
    };
    const reviewTotal = test.parameters.reduce((n, p) => n + p.ranges.filter((r) => r.needs_review).length, 0);
    const lab = draft.kind === 'lab';
    const addAlias = () => {
        const a = alias.trim();
        if (a && !aliases.some((x) => x.toLowerCase() === a.toLowerCase())) setAliases([...aliases, a]);
        setAlias('');
    };
    const signAll = async () => {
        const c = await confirm({ title: t('ad.review.signAllTitle', { n: reviewTotal }), description: t('ad.review.signAllBody'), confirmLabel: t('ad.review.signAll') });
        if (!c.confirmed) return;
        try {
            await api.post(`${A}/catalog/review-queue/sign-off`, { test_id: testId });
            toast.success(t('ad.range.signedOff'));
            await load();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : t('common.error'));
        }
    };

    return (
        <AppLayout title={test.name} wide actions={<Link href="/catalog" className="inline-flex h-9 items-center gap-2 rounded-[10px] px-3 text-sm text-ink-2 hover:bg-hover"><ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('ad.cat.tests')}</Link>}>
            <CatalogNav />
            <div className="flex flex-col gap-5">
                <FormAlert message={formError} />
                <Section title={t('ad.test.details')} hint={t('ad.test.detailsHint')}>
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {spec('name', t('ad.f.name'), 'text', { required: true })}
                        {spec('code', t('ad.f.code'), 'text', { required: true, upper: true })}
                        {spec('department_id', t('ad.f.department'), 'lookup', { lookup: 'departments', required: true })}
                        {spec('category_id', t('ad.f.category'), 'lookup', { lookup: 'categories' })}
                        {spec('kind', t('ad.f.testKind'), 'select', { options: ['lab', 'imaging', 'narrative'].map((k) => ({ value: k, label: t(`ad.tkind.${k}` as MessageKey) })), hint: t('ad.f.testKindHint') })}
                        {spec('base_price', t('ad.f.price'), 'money', { hint: t('ad.f.priceHint') })}
                        {lab ? spec('sample_type_id', t('ad.f.sampleType'), 'lookup', { lookup: 'sample-types' }) : null}
                        {lab ? spec('container_id', t('ad.f.container'), 'lookup', { lookup: 'containers' }) : null}
                        {spec('tat_hours', t('ad.f.tatHours'), 'number', { step: '1', hint: t('ad.f.tatHint') })}
                        {lab ? spec('repeat_warning_days', t('hh.f.repeatDays'), 'number', { step: '1', hint: t('hh.f.repeatDaysHint') }) : null}
                        <div className="md:col-span-2 xl:col-span-3">{spec('preparation', t('ad.f.preparation'), 'textarea', { hint: t('ad.f.preparationHint') })}</div>
                    </div>
                    <details className="mt-4 rounded-xl bg-surface-2 px-4 py-3">
                        <summary className="cursor-pointer text-sm font-medium text-ink-2">{t('ad.more')}</summary>
                        <div className="mt-3 grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {spec('short_name', t('ad.f.shortName'), 'text')}
                            {spec('method_id', t('ad.f.method'), 'lookup', { lookup: 'methods' })}
                            {spec('applicable_sex', t('ad.f.applicableSex'), 'select', { options: [{ value: 'any', label: t('ad.sex.any') }, { value: 'male', label: t('ad.sex.male') }, { value: 'female', label: t('ad.sex.female') }] })}
                            {lab ? spec('sample_volume_ml', t('ad.f.volume'), 'number', { step: '0.1' }) : null}
                            <div className="md:col-span-2 xl:col-span-3 grid grid-cols-1 gap-x-8 md:grid-cols-2">
                                <ToggleRow label={t('ad.f.fasting')} checked={draft.fasting_required} disabled={!canEdit} onChange={(v) => set('fasting_required', v)} />
                                <ToggleRow label={t('ad.f.outsourced')} hint={t('ad.f.outsourcedHint')} checked={draft.is_outsourced} disabled={!canEdit} onChange={(v) => set('is_outsourced', v)} />
                                <ToggleRow label={t('dp.test.confidential')} hint={t('dp.test.confidentialHint')} checked={draft.is_confidential} disabled={!canEdit} onChange={(v) => set('is_confidential', v)} />
                                <ToggleRow label={t('ad.active')} hint={t('ad.test.activeHint')} checked={draft.is_active} disabled={!canEdit} onChange={(v) => set('is_active', v)} />
                            </div>
                        </div>
                    </details>
                </Section>

                {lists.rows.length > 0 ? (
                    <Section title={t('ad.test.prices')} hint={t('ad.test.pricesHint')}>
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {lists.rows.map((l) => (
                                <MoneyInput key={l.id} label={l.name} value={prices[l.id] ?? ''} disabled={!can('price_lists.manage')} hint={prices[l.id] === undefined ? t('ad.test.usesBase') : undefined}
                                    onChange={(v) => setPrices((p) => { const n = { ...p }; if (v === '') delete n[l.id]; else n[l.id] = v; return n; })} />
                            ))}
                        </div>
                    </Section>
                ) : null}

                {lab ? (
                    <Section id="parameters" title={t('ad.test.parameters')} hint={t('ad.test.parametersHint')}
                        action={reviewTotal > 0 ? <div className="flex items-center gap-2"><Badge tone="warning">{t('ad.review.n', { n: reviewTotal })}</Badge>{can('results.approve') ? <Button size="sm" onClick={() => void signAll()}>{t('ad.review.signAll')}</Button> : null}</div> : null}>
                        <div className="flex flex-col gap-2">
                            {test.parameters.map((p) => <ParameterCard key={p.id} testId={testId} param={p} open={open === p.id} onToggle={() => setOpen(open === p.id ? null : p.id)} onChanged={() => void reloadParams()} readOnly={!canEdit} />)}
                            {canEdit ? <ParameterCard key="new" testId={testId} param={null} open={open === 'new'} onToggle={() => setOpen(open === 'new' ? null : 'new')} onChanged={() => { setOpen(null); void reloadParams(); }} readOnly={false} /> : null}
                        </div>
                    </Section>
                ) : (
                    <Section title={t('ad.test.narrative')} hint={t('ad.test.narrativeHint')}>
                        <div className="max-w-md">{spec('narrative_template_id', t('ad.f.template'), 'lookup', { lookup: 'narrative-templates' })}</div>
                    </Section>
                )}

                <Section title={t('ad.test.aliases')} hint={t('ad.test.aliasesHint')}>
                    <ul className="mb-3 flex flex-wrap gap-2">
                        {aliases.map((a) => (
                            <li key={a} className="inline-flex items-center gap-1 rounded-full bg-active py-1 ps-3 pe-1 text-sm text-ink">
                                {a}
                                {canEdit ? <button type="button" aria-label={t('ad.removeNamed', { name: a })} className="grid size-6 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-ink" onClick={() => setAliases(aliases.filter((x) => x !== a))}><X className="size-3.5" aria-hidden /></button> : <span className="pe-2" />}
                            </li>
                        ))}
                        {aliases.length === 0 ? <li className="text-[13px] text-ink-3">{t('ad.test.noAliases')}</li> : null}
                    </ul>
                    {canEdit ? (
                        <div className="flex max-w-md items-end gap-2">
                            <div className="flex-1"><Input label={t('ad.test.aliasLabel')} value={alias} onChange={(e) => setAlias(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addAlias(); } }} /></div>
                            <Button onClick={addAlias} icon={<Plus className="size-4" aria-hidden />}>{t('ad.add')}</Button>
                        </div>
                    ) : null}
                </Section>

                {lab ? (
                    <Section title={t('ad.test.reagents')} hint={t('ad.test.reagentsHint')}>
                        <ul className="flex flex-col gap-3">
                            {cons.map((c, i) => (
                                <li key={i} className="flex flex-wrap items-end gap-3">
                                    <div className="min-w-64 flex-1">
                                        <Select label={t('ad.test.item')} value={c.item_id} disabled={!canEdit} onChange={(e) => setCons((cs) => cs.map((x, k) => (k === i ? { ...x, item_id: e.target.value } : x)))}
                                            options={[{ value: '', label: t('ad.choose') }, ...items.rows.map((it) => ({ value: it.id, label: `${it.name}${it.code ? ` (${it.code})` : ''}` }))]} />
                                    </div>
                                    <div className="w-40"><Input label={t('ad.test.qtyPer')} type="number" step="any" min="0" value={c.quantity_per_test} disabled={!canEdit} onChange={(e) => setCons((cs) => cs.map((x, k) => (k === i ? { ...x, quantity_per_test: e.target.value } : x)))} /></div>
                                    {canEdit ? <Button variant="ghost" aria-label={t('ad.remove')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setCons((cs) => cs.filter((_, k) => k !== i))} /> : null}
                                </li>
                            ))}
                            {cons.length === 0 ? <li className="text-[13px] text-ink-3">{t('ad.test.noReagents')}</li> : null}
                        </ul>
                        {canEdit ? <div className="mt-3"><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCons((cs) => [...cs, { item_id: '', name: '', quantity_per_test: '1' }])}>{t('ad.test.addReagent')}</Button></div> : null}
                    </Section>
                ) : null}
            </div>
            {canEdit ? (
                <StickyBar note={dirty ? <span role="status">{t('ad.unsaved')}</span> : <span className="text-ink-3">{t('ad.allSaved')}</span>}>
                    <Button onClick={() => { setDraft(toDraft(test)); setPrices(Object.fromEntries(test.prices.map((p) => [p.price_list_id, String(Number(p.price))]))); setAliases(test.aliases); setErrors({}); }} disabled={!dirty}>{t('ad.discard')}</Button>
                    <Button variant="primary" loading={saving} disabled={!dirty} onClick={() => void save()} data-testid="test-save">{t('common.save')}</Button>
                </StickyBar>
            ) : null}
        </AppLayout>
    );
}
