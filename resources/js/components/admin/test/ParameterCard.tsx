import { useState } from 'react';
import { CheckCircle2, ChevronDown, Plus, Trash2, XCircle } from 'lucide-react';
import { FormAlert, useApiForm, useConfirm } from '@/components/form';
import { Badge, Button, Input, Select, useToast } from '@/components/ui';
import { ToggleRow } from '@/components/admin/kit';
import { RangeEditor } from '@/components/admin/test/RangeEditor';
import { A, useLookup, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { ParameterRow } from '@/types/admin';

const TYPES = ['numeric', 'text', 'option', 'formula'] as const;

/** One parameter of a test: a summary line that expands into its settings, options and reference ranges. */
export function ParameterCard({ testId, param, open, onToggle, onChanged, readOnly }: { testId: string; param: ParameterRow | null; open: boolean; onToggle: () => void; onChanged: () => void; readOnly: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const units = useLookup('units');
    const isNew = param === null;
    const init = {
        kind: param?.kind ?? 'parameter', code: param?.code ?? '', name: param?.name ?? '', unit_id: param?.unit_id ?? null, result_type: param?.result_type ?? 'numeric', decimals: param?.decimals ?? 1,
        formula: param?.formula ?? '', default_value: param?.default_value ?? '', allow_default: param?.allow_default ?? false, is_reportable: param?.is_reportable ?? true, is_active: param?.is_active ?? true,
    };
    const form = useApiForm<Record<string, unknown>>(init);
    const [formula, setFormula] = useState<{ ok: boolean; message: string } | null>(null);
    const [options, setOptions] = useState(param?.options ?? []);
    const [optBusy, setOptBusy] = useState(false);
    const type = form.data.result_type as string;
    const heading = form.data.kind === 'heading';
    const reviewN = param?.ranges.filter((r) => r.needs_review).length ?? 0;

    const save = async () => {
        const body: Record<string, unknown> = {
            kind: form.data.kind, code: form.data.code, name: form.data.name, is_reportable: form.data.is_reportable, is_active: form.data.is_active,
            ...(heading ? {} : {
                result_type: type, unit_id: form.data.unit_id || null, decimals: type === 'numeric' || type === 'formula' ? Number(form.data.decimals) : null,
                formula: type === 'formula' ? form.data.formula : null, allow_default: type === 'text' || type === 'option' ? Boolean(form.data.allow_default) : false,
                default_value: (type === 'text' || type === 'option') && form.data.allow_default ? form.data.default_value || null : null,
            }),
        };
        try {
            await form.submit(isNew ? 'POST' : 'PATCH', isNew ? `${A}/catalog/tests/${testId}/parameters` : `${A}/catalog/parameters/${param.id}`, body);
            toast.success(t('ad.saved'));
            onChanged();
        } catch {
            /* in form */
        }
    };
    const checkFormula = async () => {
        setFormula(null);
        try {
            const r = await api.post<Envelope<{ uses: string[] }>>(`${A}/catalog/tests/${testId}/formula-check`, { formula: form.data.formula, code: form.data.code, parameter_id: param?.id });
            setFormula({ ok: true, message: t('ad.param.formulaOk', { codes: r.data.uses.join(', ') }) });
        } catch (e) {
            setFormula({ ok: false, message: e instanceof HttpError ? (e.firstErrors.formula ?? e.message) : t('common.error') });
        }
    };
    const saveOptions = async () => {
        if (!param) return;
        setOptBusy(true);
        try {
            await api.put(`${A}/catalog/parameters/${param.id}/options`, { options: options.filter((o) => o.label.trim() !== '') });
            toast.success(t('ad.saved'));
            onChanged();
        } catch (e) {
            toast.error(e instanceof HttpError ? (e.firstErrors['options.0.label'] ?? e.message) : t('common.error'));
        } finally {
            setOptBusy(false);
        }
    };
    const remove = async () => {
        if (!param) return;
        const c = await confirm({ title: t('ad.param.deleteTitle', { name: param.name }), description: t('ad.param.deleteBody'), danger: true, confirmLabel: t('ad.delete') });
        if (!c.confirmed) return;
        try {
            await api.delete(`${A}/catalog/parameters/${param.id}`);
            onChanged();
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        }
    };
    const id = param?.id ?? 'new';
    return (
        <div className={cn('rounded-xl bg-surface-2', heading && !isNew && 'ring-1 ring-[var(--border)]')} data-testid="parameter-card">
            <button type="button" onClick={onToggle} aria-expanded={open} aria-controls={`param-${id}`} className="flex min-h-12 w-full items-center gap-3 rounded-xl px-4 py-2 text-start transition hover:bg-hover">
                <ChevronDown className={cn('size-4 shrink-0 text-ink-3 transition', open ? 'rotate-0' : '-rotate-90 rtl:rotate-90')} aria-hidden />
                <span className="min-w-0 flex-1">
                    <span className="block truncate text-[15px] font-medium text-ink">{isNew ? t('ad.param.new') : param.name}</span>
                    {!isNew ? <span className="block truncate text-[13px] text-ink-3"><span className="ltr-iso">{param.code}</span>{param.kind === 'heading' ? ` · ${t('ad.param.heading')}` : ` · ${t(`ad.rtype.${param.result_type ?? 'text'}` as MessageKey)}${param.unit ? ` · ${param.unit}` : ''}`}</span> : null}
                </span>
                {reviewN > 0 ? <Badge tone="warning">{t('ad.review.n', { n: reviewN })}</Badge> : null}
                {param && param.kind === 'parameter' && param.is_active && (param.result_type === 'numeric' || param.result_type === 'formula') && !param.ranges.some((r) => r.low !== null || r.high !== null) ? <Badge tone="danger">{t('rng.param.needed')}</Badge> : null}
                {param && param.kind === 'parameter' ? <span className="hidden text-[13px] text-ink-3 sm:inline">{t('ad.param.rangesN', { n: param.ranges.length })}</span> : null}
                {param && !param.is_active ? <Badge>{t('ad.inactive')}</Badge> : null}
            </button>
            {open ? (
                <div id={`param-${id}`} className="flex flex-col gap-5 border-t border-[var(--border)] px-4 pt-4 pb-5">
                    <FormAlert message={form.formError} />
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                        {isNew ? <Select label={t('ad.param.kind')} value={String(form.data.kind)} onChange={(e) => form.set('kind', e.target.value)} options={[{ value: 'parameter', label: t('ad.param.kind.parameter') }, { value: 'heading', label: t('ad.param.kind.heading') }]} /> : null}
                        <Input label={t('ad.f.name')} required value={String(form.data.name)} disabled={readOnly} error={form.errors.name} onChange={(e) => form.set('name', e.target.value)} />
                        <Input label={t('ad.f.code')} required value={String(form.data.code)} disabled={readOnly} error={form.errors.code} className="uppercase" hint={t('ad.param.codeHint')} onChange={(e) => form.set('code', e.target.value.toUpperCase())} />
                        {!heading ? (
                            <>
                                <Select label={t('ad.param.resultType')} value={type} disabled={readOnly} error={form.errors.result_type} onChange={(e) => form.set('result_type', e.target.value)} options={TYPES.map((x) => ({ value: x, label: t(`ad.rtype.${x}` as MessageKey) }))} />
                                <Select label={t('ad.param.unit')} value={String(form.data.unit_id ?? '')} disabled={readOnly} onChange={(e) => form.set('unit_id', e.target.value || null)} options={[{ value: '', label: t('ad.none') }, ...units.rows.map((u) => ({ value: u.id, label: u.name || u.code || '' }))]} />
                                {type === 'numeric' || type === 'formula' ? <Input label={t('ad.param.decimals')} type="number" min="0" max="6" value={String(form.data.decimals ?? '')} disabled={readOnly} error={form.errors.decimals} onChange={(e) => form.set('decimals', e.target.value)} hint={t('ad.param.decimalsHint')} /> : null}
                            </>
                        ) : null}
                    </div>
                    {type === 'formula' && !heading ? (
                        <div className="flex flex-col gap-2">
                            <Input label={t('ad.param.formula')} value={String(form.data.formula ?? '')} disabled={readOnly} error={form.errors.formula} hint={t('ad.param.formulaHint')} className="font-mono" onChange={(e) => { form.set('formula', e.target.value); setFormula(null); }} />
                            <div className="flex flex-wrap items-center gap-3">
                                <Button size="sm" onClick={() => void checkFormula()} disabled={!String(form.data.formula ?? '').trim()}>{t('ad.param.checkFormula')}</Button>
                                {formula ? <span role="status" className={cn('inline-flex items-center gap-1.5 text-[13px]', formula.ok ? 'text-success' : 'text-danger')}>{formula.ok ? <CheckCircle2 className="size-4" aria-hidden /> : <XCircle className="size-4" aria-hidden />}{formula.message}</span> : null}
                            </div>
                        </div>
                    ) : null}
                    {(type === 'text' || type === 'option') && !heading ? (
                        <div className="rounded-xl bg-surface p-4">
                            <ToggleRow label={t('ad.param.allowDefault')} hint={t('ad.param.allowDefaultHint')} checked={Boolean(form.data.allow_default)} disabled={readOnly} onChange={(v) => form.set('allow_default', v)} />
                            {form.data.allow_default ? <div className="mt-2 max-w-md"><Input label={t('ad.param.defaultValue')} value={String(form.data.default_value ?? '')} disabled={readOnly} error={form.errors.default_value} onChange={(e) => form.set('default_value', e.target.value)} /></div> : null}
                        </div>
                    ) : null}
                    <div className="rounded-xl bg-surface p-4">
                        <ToggleRow label={t('ad.param.reportable')} hint={t('ad.param.reportableHint')} checked={Boolean(form.data.is_reportable)} disabled={readOnly} onChange={(v) => form.set('is_reportable', v)} />
                        <ToggleRow label={t('ad.active')} checked={Boolean(form.data.is_active)} disabled={readOnly} onChange={(v) => form.set('is_active', v)} />
                    </div>
                    {!readOnly ? (
                        <div className="flex flex-wrap gap-2">
                            <Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="param-save">{isNew ? t('ad.param.add') : t('ad.param.save')}</Button>
                            {!isNew ? <Button variant="ghost" className="text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void remove()}>{t('ad.delete')}</Button> : null}
                        </div>
                    ) : null}

                    {!isNew && param.result_type === 'option' && !heading ? (
                        <div>
                            <h4 className="mb-2 text-[14px] font-semibold text-ink">{t('ad.param.options')}</h4>
                            <ul className="flex flex-col gap-2">
                                {options.map((o, i) => (
                                    <li key={i} className="flex flex-wrap items-end gap-3">
                                        <div className="min-w-48 flex-1"><Input label={t('ad.param.optionLabel')} value={o.label} disabled={readOnly} onChange={(e) => setOptions((os) => os.map((x, k) => (k === i ? { ...x, label: e.target.value } : x)))} /></div>
                                        <label className="flex h-10 items-center gap-2 text-sm text-ink"><input type="checkbox" className="size-[18px] accent-[var(--accent)]" checked={o.is_abnormal} disabled={readOnly} onChange={(e) => setOptions((os) => os.map((x, k) => (k === i ? { ...x, is_abnormal: e.target.checked } : x)))} />{t('ad.param.abnormal')}</label>
                                        {!readOnly ? <Button variant="ghost" size="sm" aria-label={t('ad.remove')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setOptions((os) => os.filter((_, k) => k !== i))} /> : null}
                                    </li>
                                ))}
                            </ul>
                            {!readOnly ? <div className="mt-2 flex gap-2"><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setOptions((os) => [...os, { label: '', is_abnormal: false }])}>{t('ad.param.addOption')}</Button><Button size="sm" variant="primary" loading={optBusy} onClick={() => void saveOptions()}>{t('ad.param.saveOptions')}</Button></div> : null}
                        </div>
                    ) : null}

                    {!isNew && param.kind === 'parameter' ? (
                        <div>
                            <h4 className="mb-1 text-[14px] font-semibold text-ink">{t('ad.range.title')}</h4>
                            <p className="mb-3 text-[13px] text-ink-3">{t('ad.range.hint')}</p>
                            <RangeEditor parameterId={param.id} ranges={param.ranges} numeric={param.result_type === 'numeric' || param.result_type === 'formula'} readOnly={readOnly} onChanged={onChanged} />
                        </div>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}
