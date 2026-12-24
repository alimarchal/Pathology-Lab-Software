import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { useUnsavedGuard } from '@/components/admin/kit';
import { useConfirm } from '@/components/form';
import { Button, controlClass, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

type Values = object;
const same = (a: unknown, b: unknown) => a === b || JSON.stringify(a) === JSON.stringify(b);

/**
 * State of one settings page: edits stay local until Save, which sends only the changed keys. `send` is the address, or a function for a page
 * whose values live behind several addresses. `pick` reads the page's values from the answer; without it the values just sent become the saved ones.
 */
export function useSettingsForm<T extends Values>(send: string | ((changed: Partial<T>, values: T) => Promise<unknown>), initial: T, pick?: (data: Record<string, unknown>) => T, wrap: (changed: Partial<T>) => unknown = (c) => c) {
    const { t } = useI18n();
    const toast = useToast();
    const [saved, setSaved] = useState(initial);
    const [values, setValues] = useState(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const changed = useMemo(() => Object.fromEntries(Object.entries(values).filter(([k, v]) => !same(v, saved[k as keyof T]))) as Partial<T>, [values, saved]);
    const dirty = Object.keys(changed).length > 0;
    const clear = () => { setErrors({}); setError(null); };

    const save = async (): Promise<boolean> => {
        setBusy(true);
        clear();
        try {
            const r = typeof send === 'string' ? await api.put<{ data: Record<string, unknown> }>(send, wrap(changed)) : await send(changed, values);
            const next = pick ? pick((r as { data: Record<string, unknown> }).data) : values;
            setSaved(next);
            setValues(next);
            toast.success(t('st.saved'));
            return true;
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.firstErrors);
            setError(e instanceof HttpError ? e.message : t('common.error'));
            return false;
        } finally {
            setBusy(false);
        }
    };

    return {
        values, errors, error, dirty, busy, save,
        set: <K extends keyof T>(k: K, v: T[K]) => setValues((s) => ({ ...s, [k]: v })),
        undo: () => { setValues(saved); clear(); },
    };
}

/** Asks before edits are lost: closing the tab, or following a link inside the app. */
export function useLeaveGuard(dirty: boolean): void {
    const { t } = useI18n();
    const confirm = useConfirm();
    const ask = useRef(() => confirm({ title: '' }));
    ask.current = () => confirm({ title: t('st.leave'), description: t('st.leaveHint'), confirmLabel: t('st.leaveGo'), cancelLabel: t('st.leaveStay'), danger: true });
    useUnsavedGuard(dirty);
    useEffect(() => {
        if (!dirty) return;
        let go = false;
        return router.on('before', (event) => {
            const visit = event.detail.visit;
            const here = window.location;
            // sending a form, preloading and refreshing this same page lose nothing
            if (go || visit.method !== 'get' || visit.prefetch || (visit.url.pathname === here.pathname && visit.url.search === here.search)) return;
            event.preventDefault();
            void ask.current().then((r) => {
                if (!r.confirmed) return;
                go = true;
                router.visit(visit.url.href);
            });
        });
    }, [dirty]);
}

/** The only way to save on a settings page: a bar that appears while something is unsaved and keeps an error in sight until it is solved. */
export function SaveBar({ form, disabled, testId }: { form: { dirty: boolean; busy: boolean; save: () => Promise<unknown>; undo: () => void; error?: string | null }; disabled?: boolean; testId?: string }) {
    const { t } = useI18n();
    useLeaveGuard(form.dirty);
    if (!form.dirty) return null;
    return (
        <div className="no-print anim-pop sticky bottom-3 z-20 mt-6 flex flex-wrap items-center justify-end gap-2 rounded-xl bg-surface p-3 shadow-[var(--shadow-md)] ring-1 ring-line max-md:bottom-20" data-testid="save-bar">
            {form.error ? <p role="alert" className="me-auto min-w-0 px-1 text-[13px] text-danger">{form.error}</p> : <span className="me-auto px-1 text-[13px] text-ink-3">{t('st.unsaved')}</span>}
            <Button variant="ghost" disabled={form.busy} onClick={form.undo}>{t('st.undo')}</Button>
            <Button variant="primary" loading={form.busy} disabled={disabled} onClick={() => void form.save()} data-testid={testId}>{t('common.save')}</Button>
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
