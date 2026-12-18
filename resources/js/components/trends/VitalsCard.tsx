import { useCallback, useEffect, useState } from 'react';
import { Button, Card, Input, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { Can } from '@/lib/permissions';

interface Row { id: string; height_cm: number | null; weight_kg: number | null; measured_at: string }

/** Height / weight on the patient page: feeds BMI and BMR on the optional plain-language report page. Nothing is estimated; no row means no BMI. */
export function VitalsCard({ patientId }: { patientId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const [rows, setRows] = useState<Row[] | null>(null);
    const [h, setH] = useState('');
    const [w, setW] = useState('');
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const load = useCallback(() => api.get<{ data: Row[] }>(`/patients/${patientId}/vitals`).then((r) => setRows(r.data)).catch(() => setRows([])), [patientId]);
    useEffect(() => { void load(); }, [load]);

    const save = async () => {
        setBusy(true);
        setErrors({});
        try {
            await api.post(`/patients/${patientId}/vitals`, { height_cm: h === '' ? null : Number(h), weight_kg: w === '' ? null : Number(w) });
            setH(''); setW('');
            toast.success(t('vt.saved'));
            await load();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.errors); else toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Card className="p-5 sm:p-6" data-testid="vitals-card">
            <h2 className="text-[16px] font-semibold text-ink">{t('vt.title')}</h2>
            <p className="mt-1 text-[13px] text-ink-3">{t('vt.hint')}</p>
            {rows && rows.length > 0 ? (
                <p className="mt-3 text-[14px] text-ink-2" data-testid="vitals-latest"><span className="ltr-iso">{rows.find((r) => r.height_cm !== null)?.height_cm ?? '-'} cm</span> · <span className="ltr-iso">{rows.find((r) => r.weight_kg !== null)?.weight_kg ?? '-'} kg</span> · {formatDate(rows[0]?.measured_at ?? null)}</p>
            ) : <p className="mt-3 text-[14px] text-ink-3">{t('vt.none')}</p>}
            <Can perm="patients.update">
                <div className="mt-4 grid grid-cols-2 gap-3">
                    <Input label={t('vt.height')} type="number" inputMode="decimal" min={30} max={250} step="0.1" value={h} onChange={(e) => setH(e.target.value)} error={errors.height_cm?.[0]} />
                    <Input label={t('vt.weight')} type="number" inputMode="decimal" min={1} max={400} step="0.1" value={w} onChange={(e) => setW(e.target.value)} error={errors.weight_kg?.[0]} />
                </div>
                <Button className="mt-3" variant="secondary" loading={busy} disabled={h === '' && w === ''} onClick={() => void save()} data-testid="vitals-save">{t('vt.add')}</Button>
            </Can>
        </Card>
    );
}
