import { useState } from 'react';
import { BadgeCheck, Plus, Save, Trash2 } from 'lucide-react';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Input, Select, useToast } from '@/components/ui';
import { AgeInput } from '@/components/admin/test/AgeInput';
import { A, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { RangeRow } from '@/types/admin';

const blank = (): RangeRow => ({ sex: 'any', age_min_days: 0, age_max_days: null, low: '', high: '', critical_low: '', critical_high: '', text_range: '', citation: '', source_type: '' });

const SOURCE_TYPES = ['ifcc', 'clsi', 'who', 'textbook', 'lab_defined', 'population_study'] as const;

/**
 * Reference ranges of one parameter. Every row is a wrapping grid (never a wide table), so nothing scrolls sideways.
 * Overlaps are rejected by the server with a readable message that is shown under the age field of the row.
 */
export function RangeEditor({ parameterId, ranges, onChanged, numeric, readOnly }: { parameterId: string; ranges: RangeRow[]; onChanged: () => void; numeric: boolean; readOnly: boolean }) {
    const { t } = useI18n();
    const [adding, setAdding] = useState<RangeRow | null>(null);
    return (
        <div className="flex flex-col gap-3">
            {ranges.length === 0 && !adding ? <p className="rounded-xl bg-surface-2 px-4 py-3 text-[13px] text-ink-3">{t('ad.range.none')}</p> : null}
            {ranges.map((r) => <RangeRowEditor key={`${r.id}-${r.needs_review}`} range={r} parameterId={parameterId} numeric={numeric} readOnly={readOnly} onChanged={onChanged} />)}
            {adding ? <RangeRowEditor range={adding} parameterId={parameterId} numeric={numeric} readOnly={false} isNew onChanged={() => { setAdding(null); onChanged(); }} onCancel={() => setAdding(null)} /> : null}
            {!readOnly && !adding ? <div><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setAdding(blank())}>{t('ad.range.add')}</Button></div> : null}
        </div>
    );
}

function RangeRowEditor({ range, parameterId, numeric, readOnly, onChanged, isNew, onCancel }: { range: RangeRow; parameterId: string; numeric: boolean; readOnly: boolean; onChanged: () => void; isNew?: boolean; onCancel?: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const [r, setR] = useState<RangeRow>(range);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const dirty = isNew || JSON.stringify({ ...r, needs_review: undefined }) !== JSON.stringify({ ...range, needs_review: undefined });
    const set = <K extends keyof RangeRow>(k: K, v: RangeRow[K]) => { setR((x) => ({ ...x, [k]: v })); setErrors((e) => { const { [k as string]: _d, ...rest } = e; return rest; }); };

    const body = (signOff: boolean) => ({
        sex: r.sex, age_min_days: r.age_min_days, age_max_days: r.age_max_days,
        low: r.low === '' ? null : r.low, high: r.high === '' ? null : r.high, critical_low: r.critical_low === '' ? null : r.critical_low, critical_high: r.critical_high === '' ? null : r.critical_high,
        text_range: r.text_range === '' ? null : r.text_range, ...(signOff ? { sign_off: true } : {}),
        // the source is sent only when the lab typed one (an untouched seeded range keeps its placeholder); the server demands it for any new or changed numeric range
        ...(r.citation && r.citation !== range.citation ? { citation: r.citation } : {}),
        ...(r.citation && r.citation !== range.citation && r.source_type && SOURCE_TYPES.includes(r.source_type as typeof SOURCE_TYPES[number]) ? { source_type: r.source_type } : {}),
    });
    const save = async (signOff = false) => {
        setBusy(true);
        setErrors({});
        setFormError(null);
        try {
            if (isNew) await api.post<Envelope<unknown>>(`${A}/catalog/parameters/${parameterId}/ranges`, body(signOff));
            else await api.patch<Envelope<unknown>>(`${A}/catalog/ranges/${range.id}`, body(signOff));
            toast.success(signOff ? t('ad.range.signedOff') : t('ad.saved'));
            onChanged();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) {
                setErrors(e.firstErrors);
                if (Object.keys(e.firstErrors).length === 0) setFormError(e.message);
            } else setFormError(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    const remove = async () => {
        const c = await confirm({ title: t('ad.range.deleteTitle'), danger: true, confirmLabel: t('ad.delete') });
        if (!c.confirmed) return;
        try {
            await api.delete(`${A}/catalog/ranges/${range.id}`);
            onChanged();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : t('common.error'));
        }
    };
    const sexes = [{ value: 'any', label: t('ad.sex.any') }, { value: 'male', label: t('ad.sex.male') }, { value: 'female', label: t('ad.sex.female') }];
    return (
        <div className={`rounded-xl p-3 ring-1 ${r.needs_review ? 'bg-warning-soft/40 ring-[var(--warning)]/30' : 'bg-surface-2 ring-transparent'}`} data-testid="range-row">
            <FormAlert message={formError} />
            <div className="grid grid-cols-2 gap-3 md:grid-cols-4 2xl:grid-cols-8">
                <Select label={t('ad.range.sex')} value={r.sex} disabled={readOnly} onChange={(e) => set('sex', e.target.value as RangeRow['sex'])} options={sexes} />
                <AgeInput label={t('ad.range.ageFrom')} days={r.age_min_days} disabled={readOnly} onChange={(d) => set('age_min_days', d ?? 0)} error={errors.age_min_days} />
                <AgeInput label={t('ad.range.ageTo')} days={r.age_max_days} disabled={readOnly} onChange={(d) => set('age_max_days', d)} error={errors.age_max_days} emptyLabel={t('ad.range.noLimit')} />
                {numeric ? (
                    <>
                        <Input label={t('ad.range.low')} type="number" step="any" value={r.low ?? ''} disabled={readOnly} onChange={(e) => set('low', e.target.value)} error={errors.low} />
                        <Input label={t('ad.range.high')} type="number" step="any" value={r.high ?? ''} disabled={readOnly} onChange={(e) => set('high', e.target.value)} error={errors.high} />
                        <Input label={t('ad.range.critLow')} type="number" step="any" value={r.critical_low ?? ''} disabled={readOnly} onChange={(e) => set('critical_low', e.target.value)} error={errors.critical_low} />
                        <Input label={t('ad.range.critHigh')} type="number" step="any" value={r.critical_high ?? ''} disabled={readOnly} onChange={(e) => set('critical_high', e.target.value)} error={errors.critical_high} />
                    </>
                ) : null}
                {numeric ? (
                    <>
                        <Input label={t('rng.source')} className="md:col-span-2" value={r.citation ?? ''} disabled={readOnly} onChange={(e) => set('citation', e.target.value)} error={errors.citation} hint={t('rng.sourceHint')} data-testid="range-source" />
                        <Select label={t('rng.sourceType')} value={r.source_type && SOURCE_TYPES.includes(r.source_type as typeof SOURCE_TYPES[number]) ? r.source_type : ''} disabled={readOnly} onChange={(e) => set('source_type', e.target.value)} options={[{ value: '', label: t('rng.sourceAuto') }, ...SOURCE_TYPES.map((k) => ({ value: k, label: t(`rng.type.${k}` as 'rng.type.ifcc') }))]} />
                    </>
                ) : null}
                <Input label={t('ad.range.text')} className="md:col-span-2" value={r.text_range ?? ''} disabled={readOnly} onChange={(e) => set('text_range', e.target.value)} error={errors.text_range} hint={numeric ? t('ad.range.textHint') : undefined} />
            </div>
            <div className="mt-3 flex flex-wrap items-center gap-2">
                {r.needs_review ? <Badge tone="warning">{t('ad.range.needsReview')}</Badge> : r.reviewed_at ? <Badge tone="success">{t('ad.range.reviewed')}</Badge> : null}
                <span className="flex-1" />
                {isNew ? <Button size="sm" onClick={onCancel}>{t('common.cancel')}</Button> : null}
                {!isNew && !readOnly ? <Button size="sm" variant="ghost" className="text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void remove()} aria-label={t('ad.delete')}>{t('ad.delete')}</Button> : null}
                {!readOnly && (dirty || r.needs_review) ? (
                    <>
                        {dirty ? <Button size="sm" variant="primary" icon={<Save className="size-4" aria-hidden />} loading={busy} onClick={() => void save(false)} data-testid="range-save">{isNew ? t('ad.range.addSave') : t('common.save')}</Button> : null}
                        {can('results.approve') ? <Button size="sm" icon={<BadgeCheck className="size-4" aria-hidden />} loading={busy} onClick={() => void save(true)} data-testid="range-signoff">{dirty ? t('ad.range.saveSign') : t('ad.range.sign')}</Button> : null}
                    </>
                ) : null}
            </div>
        </div>
    );
}
