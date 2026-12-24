import { useCallback, useEffect, useMemo, useState } from 'react';
import { BadgeCheck, Plus, Trash2, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, sanitizeDecimal, useConfirm } from '@/components/form';
import { Badge, Button, Input, SettingsGroup, Skeleton, Tabs, controlClass, useToast, SelectBox } from '@/components/ui';
import { Disclosure, RowInput, RowSwitch, Section, SpecField, StickyBar, useUnsavedGuard, useUrlTab, type FieldSpec } from '@/components/admin/kit';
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
const TABS = ['details', 'parameters', 'prices', 'stock'] as const;
interface Cons { item_id: string; name: string; quantity_per_test: string }

export default function TestEditor({ testId, can: pageCan }: { testId: string; can: Record<string, boolean> }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const confirm = useConfirm();
    const canEdit = can('tests.update');
    // signing a range off is a clinical decision: the page prop is stricter than the plain permission
    const canSignOff = pageCan['results.approve'] === true;
    const [tab, setTab] = useUrlTab(TABS, 'details');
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
    const lists = useLookup(can('price_lists.view') ? 'price-lists' : null);
    const items = useLookup(can('items.view') ? 'items' : null);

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
    if (!test || !draft) return <AppLayout title={t('ad.settings.i.tests')} ><Skeleton className="h-96 w-full" /></AppLayout>;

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
                const keys = Object.keys(e.firstErrors);
                if (keys.some((k) => k in draft && k !== 'base_price' && k !== 'narrative_template_id')) setTab('details');
                else if (keys.some((k) => k === 'base_price' || k.startsWith('prices'))) setTab('prices');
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

    const discard = () => {
        setDraft(toDraft(test));
        setPrices(Object.fromEntries(test.prices.map((p) => [p.price_list_id, String(Number(p.price))])));
        setAliases(test.aliases);
        setCons(test.consumables.map((c) => ({ item_id: c.item_id, name: '', quantity_per_test: String(Number(c.quantity_per_test)) })));
        setErrors({});
        setFormError(null);
    };
    const tabs = [
        { key: 'details' as const, label: t('rng.tab.details') },
        { key: 'parameters' as const, label: lab ? t('rng.tab.params') : t('ad.test.narrative'), ...(lab ? { count: test.parameters.filter((p) => p.kind === 'parameter').length } : {}) },
        { key: 'prices' as const, label: t('ad.test.prices') },
        ...(lab ? [{ key: 'stock' as const, label: t('ad.test.reagents') }] : []),
    ];
    const current = tabs.some((x) => x.key === tab) ? tab : 'details';
    const grid = 'grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3';

    return (
        <AppLayout
            title={test.name}
            crumbs={[{ label: t('ad.settings.i.tests'), href: '/catalog' }, { label: test.name }]}
            subtitle={<span className="flex flex-wrap items-center gap-x-2 gap-y-1"><span className="ltr-iso font-medium text-ink-2">{test.code}</span>{test.department ? <><span aria-hidden>·</span><span>{test.department}</span></> : null}<Badge tone={test.is_active ? 'success' : 'neutral'}>{test.is_active ? t('ad.active') : t('ad.inactive')}</Badge>{reviewTotal > 0 ? <Badge tone="warning">{t('ad.review.n', { n: reviewTotal })}</Badge> : null}</span>}
        >
            <div className="mb-4"><Tabs items={tabs} value={current} onChange={setTab} /></div>
            <div className="flex flex-col gap-5">
                <FormAlert message={formError} />
                {current === 'details' ? (
                    <>
                        <Section title={t('ad.test.details')}>
                            <div className={grid}>
                                {spec('name', t('ad.f.name'), 'text', { required: true })}
                                {spec('code', t('ad.f.code'), 'text', { required: true, upper: true })}
                                {spec('department_id', t('ad.f.department'), 'lookup', { lookup: 'departments', required: true })}
                                {spec('category_id', t('ad.f.category'), 'lookup', { lookup: 'categories' })}
                                {lab ? spec('sample_type_id', t('ad.f.sampleType'), 'lookup', { lookup: 'sample-types' }) : null}
                                {lab ? spec('container_id', t('ad.f.container'), 'lookup', { lookup: 'containers' }) : null}
                                {spec('tat_hours', t('ad.f.tatHours'), 'number', { step: '1' })}
                                <div className="md:col-span-2">{spec('preparation', t('ad.f.preparation'), 'textarea', { hint: t('ad.f.preparationHint') })}</div>
                            </div>
                            <Disclosure label={t('ad.more')} className="mt-4">
                                <div className={`mt-3 ${grid}`}>
                                    {spec('kind', t('ad.f.testKind'), 'select', { options: ['lab', 'imaging', 'narrative'].map((k) => ({ value: k, label: t(`ad.tkind.${k}` as MessageKey) })), hint: t('ad.f.testKindHint') })}
                                    {spec('short_name', t('ad.f.shortName'), 'text')}
                                    {spec('method_id', t('ad.f.method'), 'lookup', { lookup: 'methods' })}
                                    {spec('applicable_sex', t('ad.f.applicableSex'), 'select', { options: [{ value: 'any', label: t('ad.sex.any') }, { value: 'male', label: t('ad.sex.male') }, { value: 'female', label: t('ad.sex.female') }] })}
                                    {lab ? spec('sample_volume_ml', t('ad.f.volume'), 'number', { step: '0.1' }) : null}
                                    {lab ? spec('repeat_warning_days', t('hh.f.repeatDays'), 'number', { step: '1', hint: t('hh.f.repeatDaysHint') }) : null}
                                </div>
                            </Disclosure>
                        </Section>

                        <SettingsGroup title={t('rng.test.rules')}>
                            <RowSwitch label={t('ad.active')} help={t('ad.test.activeHint')} checked={draft.is_active} disabled={!canEdit} onChange={(v) => set('is_active', v)} />
                            <RowSwitch label={t('ad.f.fasting')} checked={draft.fasting_required} disabled={!canEdit} onChange={(v) => set('fasting_required', v)} />
                            <RowSwitch label={t('ad.f.outsourced')} help={t('ad.f.outsourcedHint')} checked={draft.is_outsourced} disabled={!canEdit} onChange={(v) => set('is_outsourced', v)} />
                            <RowSwitch label={t('dp.test.confidential')} help={t('dp.test.confidentialHint')} checked={draft.is_confidential} disabled={!canEdit} onChange={(v) => set('is_confidential', v)} />
                        </SettingsGroup>

                        <Section title={t('ad.test.aliases')} hint={t('ad.test.aliasesHint')}>
                            {aliases.length > 0 ? (
                                <ul className="mb-3 flex flex-wrap gap-2">
                                    {aliases.map((a) => (
                                        <li key={a} className="inline-flex items-center gap-1 rounded-full bg-active py-1 ps-3 pe-1 text-[13px] text-ink">
                                            {a}
                                            {canEdit ? <button type="button" aria-label={t('ad.removeNamed', { name: a })} className="grid size-6 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-ink" onClick={() => setAliases(aliases.filter((x) => x !== a))}><X className="size-3.5" aria-hidden /></button> : <span className="pe-2" />}
                                        </li>
                                    ))}
                                </ul>
                            ) : canEdit ? null : <p className="text-[13px] text-ink-3">{t('ad.test.noAliases')}</p>}
                            {canEdit ? (
                                <div className="flex max-w-md items-end gap-2">
                                    <div className="flex-1"><Input label={t('ad.test.aliasLabel')} value={alias} onChange={(e) => setAlias(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addAlias(); } }} /></div>
                                    <Button className="h-10" onClick={addAlias} icon={<Plus className="size-4" aria-hidden />}>{t('ad.add')}</Button>
                                </div>
                            ) : null}
                        </Section>
                    </>
                ) : null}

                {current === 'parameters' && lab ? (
                    <section id="parameters" className="flex flex-col gap-3">
                        {reviewTotal > 0 && canSignOff ? <div className="flex justify-end"><Button onClick={() => void signAll()} icon={<BadgeCheck className="size-4" aria-hidden />}>{t('ad.review.signAll')} ({reviewTotal})</Button></div> : null}
                        <div className="divide-y divide-line overflow-hidden rounded-2xl bg-surface shadow-sm">
                            {test.parameters.map((p) => <ParameterCard key={p.id} testId={testId} param={p} open={open === p.id} onToggle={() => setOpen(open === p.id ? null : p.id)} onChanged={() => void reloadParams()} readOnly={!canEdit} canSignOff={canSignOff} />)}
                            {canEdit ? <ParameterCard key="new" testId={testId} param={null} open={open === 'new'} onToggle={() => setOpen(open === 'new' ? null : 'new')} onChanged={() => { setOpen(null); void reloadParams(); }} readOnly={false} canSignOff={canSignOff} /> : null}
                        </div>
                    </section>
                ) : null}
                {current === 'parameters' && !lab ? (
                    <Section title={t('ad.test.narrative')} hint={t('ad.test.narrativeHint')}>
                        <div className="max-w-md">{spec('narrative_template_id', t('ad.f.template'), 'lookup', { lookup: 'narrative-templates' })}</div>
                    </Section>
                ) : null}

                {current === 'prices' ? (
                    <SettingsGroup className="max-w-3xl">
                        <RowInput label={t('ad.pl.base')} value={draft.base_price} error={errors.base_price} disabled={!canEdit} inputMode="decimal" dir="ltr" className="text-end tabular-nums" onChange={(v) => set('base_price', sanitizeDecimal(v))} />
                        {lists.rows.map((l) => (
                            <RowInput key={l.id} label={l.name} value={prices[l.id] ?? ''} placeholder={draft.base_price} disabled={!can('price_lists.manage')} inputMode="decimal" dir="ltr" className="text-end tabular-nums"
                                help={prices[l.id] === undefined ? t('ad.test.usesBase') : undefined}
                                onChange={(raw) => { const v = sanitizeDecimal(raw); setPrices((p) => { const n = { ...p }; if (v === '') delete n[l.id]; else n[l.id] = v; return n; }); }} />
                        ))}
                    </SettingsGroup>
                ) : null}

                {current === 'stock' ? (
                    <Section title={t('ad.test.reagents')} hint={t('ad.test.reagentsHint')}>
                        {cons.length === 0 ? <p className="text-[13px] text-ink-3">{t('ad.test.noReagents')}</p> : (
                            <table className="w-full max-w-3xl text-[13px]">
                                <thead><tr className="text-xs text-ink-3"><th scope="col" className="pb-2 text-start font-medium">{t('ad.test.item')}</th><th scope="col" className="w-36 pb-2 ps-3 text-start font-medium">{t('ad.test.qtyPer')}</th><th className="w-12"><span className="sr-only">{t('ad.remove')}</span></th></tr></thead>
                                <tbody>
                                    {cons.map((c, i) => (
                                        <tr key={i}>
                                            <td className="py-1">
                                                <SelectBox aria-label={t('ad.test.item')} className={controlClass} value={c.item_id} disabled={!canEdit} onChange={(e) => setCons((cs) => cs.map((x, k) => (k === i ? { ...x, item_id: e.target.value } : x)))}>
                                                    <option value="">{t('ad.choose')}</option>
                                                    {items.rows.map((it) => <option key={it.id} value={it.id}>{it.name}{it.code ? ` (${it.code})` : ''}</option>)}
                                                </SelectBox>
                                            </td>
                                            <td className="py-1 ps-3"><input aria-label={t('ad.test.qtyPer')} className={controlClass} type="number" step="any" min="0" value={c.quantity_per_test} disabled={!canEdit} onChange={(e) => setCons((cs) => cs.map((x, k) => (k === i ? { ...x, quantity_per_test: e.target.value } : x)))} /></td>
                                            <td className="py-1 text-end">{canEdit ? <Button variant="ghost" size="sm" aria-label={t('ad.remove')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setCons((cs) => cs.filter((_, k) => k !== i))} /> : null}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                        {canEdit ? <div className="mt-3"><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setCons((cs) => [...cs, { item_id: '', name: '', quantity_per_test: '1' }])}>{t('ad.test.addReagent')}</Button></div> : null}
                    </Section>
                ) : null}
            </div>
            {canEdit && dirty ? (
                <StickyBar note={<span role="status">{t('ad.unsaved')}</span>}>
                    <Button onClick={discard}>{t('ad.discard')}</Button>
                    <Button variant="primary" loading={saving} onClick={() => void save()} data-testid="test-save">{t('common.save')}</Button>
                </StickyBar>
            ) : null}
        </AppLayout>
    );
}
