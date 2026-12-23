import { useMemo, useState, type ReactNode } from 'react';
import { Button, controlClass, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

type Values = Record<string, unknown>;

/** State of one settings page: edits stay local until Save, which sends only the changed keys to `url`. */
export function useSettingsForm<T extends Values>(url: string, initial: T, pick: (data: Record<string, unknown>) => T, wrap: (changed: Partial<T>) => unknown = (c) => c) {
    const { t } = useI18n();
    const toast = useToast();
    const [saved, setSaved] = useState(initial);
    const [values, setValues] = useState(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const changed = useMemo(() => Object.fromEntries(Object.entries(values).filter(([k, v]) => v !== saved[k])) as Partial<T>, [values, saved]);
    const dirty = Object.keys(changed).length > 0;

    const save = async () => {
        setBusy(true);
        setErrors({});
        try {
            const r = await api.put<{ data: Record<string, unknown> }>(url, wrap(changed));
            const next = pick(r.data);
            setSaved(next);
            setValues(next);
            toast.success(t('st.saved'));
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.firstErrors);
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    return {
        values, errors, dirty, busy, save,
        set: <K extends keyof T>(k: K, v: T[K]) => setValues((s) => ({ ...s, [k]: v })),
        undo: () => { setValues(saved); setErrors({}); },
    };
}

/** Appears only while something is unsaved. */
export function SaveBar({ form }: { form: { dirty: boolean; busy: boolean; save: () => Promise<void>; undo: () => void } }) {
    const { t } = useI18n();
    if (!form.dirty) return null;
    return (
        <div className="anim-pop sticky bottom-3 z-20 mt-6 flex items-center justify-end gap-2 rounded-xl bg-surface p-3 shadow-[var(--shadow-md)] ring-1 ring-line max-lg:bottom-20" data-testid="save-bar">
            <span className="me-auto px-1 text-[13px] text-ink-3">{t('st.unsaved')}</span>
            <Button variant="ghost" onClick={form.undo}>{t('st.undo')}</Button>
            <Button variant="primary" loading={form.busy} onClick={() => void form.save()}>{t('common.save')}</Button>
        </div>
    );
}

/** One choice out of a few, all visible. */
export function Choice<V extends string>({ label, value, options, onChange, disabled, testId }: { label: string; value: V; options: ReadonlyArray<{ value: V; label: string; icon?: ReactNode }>; onChange: (v: V) => void; disabled?: boolean; testId?: string }) {
    return (
        <div role="radiogroup" aria-label={label} data-testid={testId} className="flex w-full gap-0.5 rounded-[10px] bg-active p-0.5">
            {options.map((o) => (
                <button
                    key={o.value}
                    type="button"
                    role="radio"
                    aria-checked={value === o.value}
                    disabled={disabled}
                    onClick={() => onChange(o.value)}
                    data-testid={testId ? `${testId}-${o.value}` : undefined}
                    className={cn('inline-flex h-8 flex-1 items-center justify-center gap-1.5 rounded-lg px-2.5 text-[13px] font-medium whitespace-nowrap transition disabled:opacity-60', value === o.value ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}
                >
                    {o.icon}
                    {o.label}
                </button>
            ))}
        </div>
    );
}

/** Bare text/number control for a SettingRow (the row carries the visible label). */
export function RowInput({ label, value, onChange, unit, invalid, ...rest }: { label: string; value: string; onChange: (v: string) => void; unit?: string; invalid?: boolean; type?: string; inputMode?: 'numeric' | 'decimal' | 'tel' | 'email'; maxLength?: number; disabled?: boolean }) {
    return (
        <div className="relative">
            <input aria-label={label} aria-invalid={invalid || undefined} value={value} onChange={(e) => onChange(e.target.value)} className={cn(controlClass, unit && 'pe-16')} {...rest} />
            {unit ? <span className="pointer-events-none absolute end-3 top-1/2 -translate-y-1/2 text-[13px] text-ink-3">{unit}</span> : null}
        </div>
    );
}
