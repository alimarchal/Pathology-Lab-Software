import { useId } from 'react';
import { Field, controlClass, SelectBox } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

type Unit = 'days' | 'months' | 'years';
const DIV: Record<Unit, number> = { days: 1, months: 30, years: 365 };

export function bestUnit(days: number | null): Unit {
    if (days === null || days === 0) return 'years';
    if (days % 365 === 0) return 'years';
    if (days % 30 === 0) return 'months';
    return 'days';
}

/** Age bound stored in days, edited in the most natural unit (days / months / years). Empty = no limit. */
export function AgeInput({ label, days, onChange, error, disabled, emptyLabel }: { label: string; days: number | null; onChange: (d: number | null) => void; error?: string; disabled?: boolean; emptyLabel?: string }) {
    const { t } = useI18n();
    const id = useId();
    const unit = bestUnit(days);
    const shown = days === null ? '' : String(days / DIV[unit]);
    const set = (v: string, u: Unit) => onChange(v === '' ? null : Math.round(Number(v) * DIV[u]));
    return (
        <Field id={id} label={label} error={error}>
            <div className="flex gap-1.5">
                <input id={id} type="number" min="0" step="any" inputMode="decimal" value={shown} disabled={disabled} placeholder={emptyLabel} aria-invalid={error ? true : undefined}
                    onChange={(e) => set(e.target.value, unit)} className={cn(controlClass, 'min-w-0 flex-1')} />
                <SelectBox aria-label={`${label} (${t('ad.age.unit')})`} value={unit} disabled={disabled} onChange={(e) => set(shown, e.target.value as Unit)} className={cn(controlClass, '!w-[92px] shrink-0 !px-2')}>
                    <option value="days">{t('ad.age.days')}</option>
                    <option value="months">{t('ad.age.months')}</option>
                    <option value="years">{t('ad.age.years')}</option>
                </SelectBox>
            </div>
        </Field>
    );
}
