import { useCallback, useEffect, useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { AsyncSelect, FormAlert, type AsyncOption } from '@/components/form';
import { Button, Input, Select, useToast } from '@/components/ui';
import { A, endpointLoaderForParams, trimNumber, useLookup, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

interface Target { id: string; parameter_id: string; parameter: string; code: string; instrument_id: string | null; instrument: string | null; mean: string; sd: string }

/** Mean and SD per parameter (optionally per instrument) of one QC material. These feed the Levey-Jennings limits. */
export function QcTargets({ materialId }: { materialId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const instruments = useLookup('instruments');
    const [rows, setRows] = useState<Target[] | null>(null);
    const [param, setParam] = useState<AsyncOption | null>(null);
    const [instrument, setInstrument] = useState('');
    const [mean, setMean] = useState('');
    const [sd, setSd] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const editable = can('qc.approve');
    const load = useCallback(() => api.get<{ data: Target[] }>(`${A}/qc/materials/${materialId}/targets`).then((r) => setRows(r.data)).catch(() => setError(t('common.error'))), [materialId, t]);
    useEffect(() => { void load(); }, [load]);

    const add = async () => {
        setError(null);
        setErrors({});
        try {
            await api.put<Envelope<unknown>>(`${A}/qc/materials/${materialId}/targets`, { parameter_id: param?.value, instrument_id: instrument || null, mean, sd });
            setParam(null); setMean(''); setSd('');
            toast.success(t('ad.saved'));
            await load();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.firstErrors);
            else setError(e instanceof Error ? e.message : t('common.error'));
        }
    };
    const remove = async (id: string) => {
        try { await api.delete(`${A}/qc/targets/${id}`); await load(); } catch (e) { setError(e instanceof Error ? e.message : t('common.error')); }
    };

    return (
        <section className="rounded-xl bg-active/60 p-4" aria-label={t('ad.qc.targets')}>
            <h3 className="text-[15px] font-semibold text-ink">{t('ad.qc.targets')}</h3>
            <p className="mb-3 text-[13px] text-ink-3">{t('ad.qc.targetsHint')}</p>
            <FormAlert message={error} />
            {rows === null ? null : rows.length === 0 ? <p className="py-2 text-sm text-ink-3">{t('ad.qc.noTargets')}</p> : (
                <ul className="divide-y divide-[var(--border)]">
                    {rows.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                            <span className="min-w-0"><span className="font-medium text-ink">{r.parameter}</span> <span className="text-ink-3">{r.code}{r.instrument ? ` · ${r.instrument}` : ''}</span></span>
                            <span className="flex items-center gap-3 tabular-nums">
                                <span>{t('ad.qc.mean')} {trimNumber(r.mean)}</span><span>SD {trimNumber(r.sd)}</span>
                                {editable ? <Button size="sm" variant="ghost" aria-label={t('ad.delete')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void remove(r.id)} /> : null}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {editable ? (
                <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div className="sm:col-span-2"><AsyncSelect label={t('ad.f.parameter')} value={param} onChange={setParam} loader={endpointLoaderForParams} error={errors.parameter_id} /></div>
                    <Select label={t('ad.f.instrument')} value={instrument} onChange={(e) => setInstrument(e.target.value)} options={[{ value: '', label: t('ad.qc.anyInstrument') }, ...instruments.rows.map((i) => ({ value: i.id, label: i.name }))]} />
                    <div className="grid grid-cols-2 gap-3">
                        <Input label={t('ad.qc.mean')} type="number" step="any" value={mean} onChange={(e) => setMean(e.target.value)} error={errors.mean} />
                        <Input label="SD" type="number" step="any" value={sd} onChange={(e) => setSd(e.target.value)} error={errors.sd} />
                    </div>
                    <div className="sm:col-span-2"><Button variant="secondary" icon={<Plus className="size-4" aria-hidden />} disabled={!param || mean === '' || sd === ''} onClick={() => void add()}>{t('ad.qc.addTarget')}</Button></div>
                </div>
            ) : null}
        </section>
    );
}
