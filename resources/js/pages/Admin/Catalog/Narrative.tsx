import { useEffect, useMemo, useState } from 'react';
import { ArrowDown, ArrowUp, ChevronDown, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Checkbox, Input, Select, Skeleton, Textarea, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { Section, StickyBar, ToggleRow, useUnsavedGuard } from '@/components/admin/kit';
import { A, useLookup } from '@/lib/admin/api';
import { cn } from '@/lib/cn';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

const MODALITIES = ['ultrasound', 'xray', 'ecg', 'echo', 'doppler', 'ct', 'mri', 'histopathology', 'cytology', 'other'];
const FIELD_TYPES = ['text', 'rich_text', 'measurement', 'select', 'table'];

interface TplRow { id: string; code: string; name: string; modality: string; department: string | null; sections_count: number; is_active: boolean }
interface Sec { id?: string; key: string; title: string; default_text: string; field_type: string; unit: string; options: string; normal_low: string; normal_high: string; required: boolean }
interface Tpl { id?: string; code: string; name: string; modality: string; department_id: string | null; description: string; impression_default: string; language: string; is_active: boolean; sections: Sec[] }

const emptyTpl = (): Tpl => ({ code: '', name: '', modality: 'ultrasound', department_id: null, description: '', impression_default: '', language: 'en', is_active: true, sections: [{ key: 'findings', title: 'Findings', default_text: '', field_type: 'rich_text', unit: '', options: '', normal_low: '', normal_high: '', required: false }] });

export default function Narrative() {
    const { t } = useI18n();
    const { can } = usePermission();
    const defaults = useMemo(() => ({ sort: 'sort_order' }), []);
    const list = useFetchList<TplRow>(`${A}/catalog/narrative-templates`, { defaults, syncUrl: false });
    const [editing, setEditing] = useState<string | 'new' | null>(null);
    const filters: FilterDef[] = [
        { key: 'modality', type: 'select', label: t('ad.nar.modality'), options: MODALITIES.map((m) => ({ value: m, label: t(`ad.mod.${m}` as MessageKey) })) },
        { key: 'is_active', type: 'select', label: t('ad.status'), options: [{ value: '1', label: t('ad.active') }, { value: '0', label: t('ad.inactive') }] },
    ];
    const columns: DataListColumn<TplRow>[] = [
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso font-medium">{r.code}</span>, value: (r) => r.code },
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => r.name, value: (r) => r.name },
        { key: 'modality', header: t('ad.nar.modality'), sortKey: 'modality', cell: (r) => t(`ad.mod.${r.modality}` as MessageKey), value: (r) => r.modality },
        { key: 'sections', header: t('ad.nar.sections'), align: 'end', cell: (r) => r.sections_count, value: (r) => r.sections_count },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => <Badge tone={r.is_active ? 'success' : 'neutral'}>{r.is_active ? t('ad.active') : t('ad.inactive')}</Badge>, value: (r) => (r.is_active ? t('ad.active') : t('ad.inactive')) },
    ];
    if (editing) return <TemplateEditor id={editing === 'new' ? null : editing} onDone={(changed) => { setEditing(null); if (changed) list.reload(); }} />;
    return (
        <SettingsLayout wide title={t('ad.settings.i.narrative')} actions={can('narrative_templates.manage') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEditing('new')} data-testid="tpl-new">{t('ad.new', { what: t('ad.n.template') })}</Button> : undefined}>
            <CatalogNav />
            <DataList<TplRow> id="catalog-narrative" title={t('ad.cat.narrative')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="name" onRowClick={(r) => setEditing(r.id)} emptyTitle={t('ad.nar.empty')} emptyDescription={t('ad.nar.emptyHint')} />
        </SettingsLayout>
    );
}

function TemplateEditor({ id, onDone }: { id: string | null; onDone: (changed: boolean) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const canEdit = can('narrative_templates.manage');
    const departments = useLookup('departments');
    const [tpl, setTpl] = useState<Tpl | null>(id ? null : emptyTpl());
    const [dirty, setDirty] = useState(!id);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [open, setOpen] = useState<number | null>(null);
    useUnsavedGuard(dirty);

    useEffect(() => {
        if (!id) return;
        void api.get<{ data: Omit<Tpl, 'sections'> & { sections: Array<Omit<Sec, 'options'> & { options: string[] | null }> } }>(`${A}/catalog/narrative-templates/${id}`).then((r) => {
            const d = r.data;
            setTpl({ ...d, description: d.description ?? '', impression_default: d.impression_default ?? '', sections: d.sections.map((s) => ({ ...s, default_text: s.default_text ?? '', unit: s.unit ?? '', options: (s.options ?? []).join('\n'), normal_low: s.normal_low ?? '', normal_high: s.normal_high ?? '' })) });
        });
    }, [id]);
    if (!tpl) return <AppLayout title={t('ad.settings.i.narrative')}><Skeleton className="h-96 w-full" /></AppLayout>;

    const setField = <K extends keyof Tpl>(k: K, v: Tpl[K]) => { setTpl({ ...tpl, [k]: v }); setDirty(true); setErrors((e) => { const { [k as string]: _x, ...r } = e; return r; }); };
    const setSec = (i: number, p: Partial<Sec>) => { setTpl({ ...tpl, sections: tpl.sections.map((s, k) => (k === i ? { ...s, ...p } : s)) }); setDirty(true); };
    const move = (i: number, d: -1 | 1) => { const s = [...tpl.sections]; const j = i + d; if (j < 0 || j >= s.length) return; [s[i], s[j]] = [s[j]!, s[i]!]; setTpl({ ...tpl, sections: s }); setDirty(true); setOpen(open === i ? j : open === j ? i : open); };
    const slug = (v: string) => v.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40);

    const save = async () => {
        setSaving(true);
        setErrors({});
        setFormError(null);
        const body = {
            code: tpl.code, name: tpl.name, modality: tpl.modality, department_id: tpl.department_id, description: tpl.description || null, impression_default: tpl.impression_default || null, language: tpl.language, is_active: tpl.is_active,
            sections: tpl.sections.map((s) => ({
                key: s.key || slug(s.title), title: s.title, default_text: s.default_text || null, field_type: s.field_type, unit: s.unit || null,
                options: s.field_type === 'select' ? s.options.split('\n').map((o) => o.trim()).filter(Boolean) : null, normal_low: s.normal_low === '' ? null : s.normal_low, normal_high: s.normal_high === '' ? null : s.normal_high, required: s.required,
            })),
        };
        try {
            if (id) await api.patch(`${A}/catalog/narrative-templates/${id}`, body);
            else await api.post(`${A}/catalog/narrative-templates`, body);
            toast.success(t('ad.saved'));
            setDirty(false);
            onDone(true);
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) {
                setErrors(e.firstErrors);
                const bad = Object.keys(e.firstErrors).find((k) => k.startsWith('sections.'));
                if (bad) setOpen(Number(bad.split('.')[1]));
                setFormError(t('ad.fixErrors'));
            } else setFormError(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setSaving(false);
        }
    };
    const remove = async () => {
        if (!id) return;
        const c = await confirm({ title: t('ad.delete.title', { what: t('ad.n.template') }), description: t('ad.delete.body'), danger: true, confirmLabel: t('ad.delete') });
        if (!c.confirmed) return;
        try {
            await api.delete(`${A}/catalog/narrative-templates/${id}`);
            onDone(true);
        } catch (e) {
            toast.error(e instanceof HttpError && e.reason === 'in_use' ? t('ad.inUse') : e instanceof Error ? e.message : t('common.error'));
        }
    };
    return (
        <AppLayout title={tpl.name || t('ad.new', { what: t('ad.n.template') })} actions={<Button onClick={() => onDone(false)}>{t('ad.back')}</Button>}>
            <div className="flex flex-col gap-5">
                <FormAlert message={formError} />
                <Section title={t('ad.nar.header')}>
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                        <Input label={t('ad.f.code')} required className="uppercase" value={tpl.code} disabled={!canEdit} error={errors.code} onChange={(e) => setField('code', e.target.value.toUpperCase())} />
                        <Input label={t('ad.f.name')} required value={tpl.name} disabled={!canEdit} error={errors.name} onChange={(e) => setField('name', e.target.value)} />
                        <Select label={t('ad.nar.modality')} value={tpl.modality} disabled={!canEdit} onChange={(e) => setField('modality', e.target.value)} options={MODALITIES.map((m) => ({ value: m, label: t(`ad.mod.${m}` as MessageKey) }))} />
                        <Select label={t('ad.f.department')} value={tpl.department_id ?? ''} disabled={!canEdit} onChange={(e) => setField('department_id', e.target.value || null)} options={[{ value: '', label: t('ad.none') }, ...departments.rows.map((d) => ({ value: d.id, label: d.name }))]} />
                        <div className="md:col-span-2"><Textarea label={t('ad.nar.impression')} hint={t('ad.nar.impressionHint')} value={tpl.impression_default} disabled={!canEdit} onChange={(e) => setField('impression_default', e.target.value)} /></div>
                        <div className="md:col-span-2"><Textarea label={t('ad.f.description')} value={tpl.description} disabled={!canEdit} onChange={(e) => setField('description', e.target.value)} /></div>
                    </div>
                    <ToggleRow label={t('ad.active')} checked={tpl.is_active} disabled={!canEdit} onChange={(v) => setField('is_active', v)} />
                </Section>
                <Section title={t('ad.nar.sections')} hint={t('ad.nar.sectionsHint')}>
                    <ol className="-my-2 divide-y divide-line">
                        {tpl.sections.map((s, i) => (
                            <li key={i} className="py-1" data-testid="tpl-section">
                                <div className="flex min-h-11 items-center gap-1">
                                    <button type="button" aria-expanded={open === i} onClick={() => setOpen(open === i ? null : i)} className="flex min-w-0 flex-1 items-center gap-2.5 rounded-lg py-2 text-start hover:bg-hover">
                                        <ChevronDown className={cn('size-4 shrink-0 text-ink-3 transition', open !== i && '-rotate-90 rtl:rotate-90')} aria-hidden />
                                        <span className="truncate text-[14px] font-medium text-ink">{s.title || t('ad.nar.addSection')}</span>
                                        <span className="shrink-0 text-[13px] text-ink-3">{t(`ad.ftype.${s.field_type}` as MessageKey)}{s.required ? ` · ${t('ad.nar.required')}` : ''}</span>
                                    </button>
                                    {canEdit ? (
                                        <>
                                            <Button size="sm" variant="ghost" aria-label={t('ad.moveUp')} icon={<ArrowUp className="size-4" aria-hidden />} onClick={() => move(i, -1)} disabled={i === 0} />
                                            <Button size="sm" variant="ghost" aria-label={t('ad.moveDown')} icon={<ArrowDown className="size-4" aria-hidden />} onClick={() => move(i, 1)} disabled={i === tpl.sections.length - 1} />
                                            <Button size="sm" variant="ghost" className="text-danger" aria-label={t('ad.remove')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => { setTpl({ ...tpl, sections: tpl.sections.filter((_, k) => k !== i) }); setDirty(true); setOpen(null); }} />
                                        </>
                                    ) : null}
                                </div>
                                {open === i ? <div className="pt-2 pb-4 sm:ps-6">
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
                                    <Input label={t('ad.nar.secTitle')} required value={s.title} disabled={!canEdit} error={errors[`sections.${i}.title`]} onChange={(e) => setSec(i, { title: e.target.value, key: s.id ? s.key : slug(e.target.value) })} />
                                    <Select label={t('ad.nar.fieldType')} value={s.field_type} disabled={!canEdit} onChange={(e) => setSec(i, { field_type: e.target.value })} options={FIELD_TYPES.map((f) => ({ value: f, label: t(`ad.ftype.${f}` as MessageKey) }))} hint={t(`ad.ftype.${s.field_type}.hint` as MessageKey)} />
                                    {s.field_type === 'measurement' || s.field_type === 'table' ? <Input label={t('ad.param.unit')} value={s.unit} disabled={!canEdit} onChange={(e) => setSec(i, { unit: e.target.value })} /> : null}
                                    {s.field_type === 'measurement' ? (
                                        <div className="grid grid-cols-2 gap-3">
                                            <Input label={t('ad.range.low')} type="number" step="any" value={s.normal_low} disabled={!canEdit} onChange={(e) => setSec(i, { normal_low: e.target.value })} />
                                            <Input label={t('ad.range.high')} type="number" step="any" value={s.normal_high} disabled={!canEdit} error={errors[`sections.${i}.normal_high`]} onChange={(e) => setSec(i, { normal_high: e.target.value })} />
                                        </div>
                                    ) : null}
                                    {s.field_type === 'select' ? <div className="md:col-span-2"><Textarea label={t('ad.nar.options')} hint={t('ad.nar.optionsHint')} value={s.options} disabled={!canEdit} error={errors[`sections.${i}.options`]} onChange={(e) => setSec(i, { options: e.target.value })} /></div> : null}
                                    <div className="md:col-span-2"><Textarea label={t('ad.nar.defaultText')} hint={t('ad.nar.defaultHint')} value={s.default_text} disabled={!canEdit} onChange={(e) => setSec(i, { default_text: e.target.value })} /></div>
                                </div>
                                <div className="mt-3"><Checkbox label={t('ad.nar.required')} checked={s.required} disabled={!canEdit} onChange={(e) => setSec(i, { required: e.target.checked })} /></div>
                                </div> : null}
                            </li>
                        ))}
                    </ol>
                    {canEdit ? <div className="mt-3"><Button icon={<Plus className="size-4" aria-hidden />} onClick={() => { setTpl({ ...tpl, sections: [...tpl.sections, { key: '', title: '', default_text: '', field_type: 'text', unit: '', options: '', normal_low: '', normal_high: '', required: false }] }); setDirty(true); setOpen(tpl.sections.length); }}>{t('ad.nar.addSection')}</Button></div> : null}
                </Section>
            </div>
            {canEdit ? <StickyBar note={dirty ? <span role="status">{t('ad.unsaved')}</span> : undefined}>
                {id && canEdit ? <Button variant="ghost" className="me-auto text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void remove()}>{t('ad.delete')}</Button> : null}
                {canEdit ? <Button variant="primary" loading={saving} disabled={!dirty} onClick={() => void save()} data-testid="tpl-save">{t('common.save')}</Button> : null}
            </StickyBar> : null}
        </AppLayout>
    );
}
