import { forwardRef, useId, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes } from 'react';
import { ChevronDown } from 'lucide-react';
import { cn } from '@/lib/cn';

export const controlClass =
    'h-10 w-full rounded-[10px] bg-surface px-3 text-sm text-ink placeholder:text-ink-3 shadow-[0_0_0_1px_var(--border-strong)] transition focus:shadow-[0_0_0_1px_var(--accent),var(--ring)] disabled:opacity-50 aria-[invalid=true]:shadow-[0_0_0_1px_var(--danger)]';

export interface FieldMeta {
    label: string;
    hint?: string;
    /** Validation message (Laravel 422 / Inertia errors). */
    error?: string;
    required?: boolean;
}

interface FieldProps extends FieldMeta {
    /** id of the control; the label points at it. */
    id: string;
    children: ReactNode;
    className?: string;
}

/** Label + control slot + hint/error. Every form control in the kit is built on this. */
export function Field({ label, hint, error, required, id, children, className }: FieldProps) {
    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label htmlFor={id} className="text-[13px] font-medium text-ink-2">
                {label}
                {required ? (
                    <span className="ms-0.5 text-danger" aria-hidden>
                        *
                    </span>
                ) : null}
            </label>
            {children}
            {error ? (
                <p id={`${id}-error`} role="alert" className="text-xs text-danger">
                    {error}
                </p>
            ) : hint ? (
                <p id={`${id}-hint`} className="text-xs text-ink-3">
                    {hint}
                </p>
            ) : null}
        </div>
    );
}

/** aria props wiring a control to its Field message. */
export function describe(id: string, error?: string, hint?: string): { 'aria-invalid'?: true; 'aria-describedby'?: string } {
    return {
        'aria-invalid': error ? true : undefined,
        'aria-describedby': error ? `${id}-error` : hint ? `${id}-hint` : undefined,
    };
}

export interface InputProps extends InputHTMLAttributes<HTMLInputElement>, FieldMeta {}

export const Input = forwardRef<HTMLInputElement, InputProps>(function Input({ label, hint, error, className, id, required, ...rest }, ref) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <input ref={ref} id={fieldId} required={required} {...describe(fieldId, error, hint)} className={cn(controlClass, className)} {...rest} />
        </Field>
    );
});

export interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement>, FieldMeta {
    options: ReadonlyArray<{ value: string; label: string }>;
}

export const Select = forwardRef<HTMLSelectElement, SelectProps>(function Select(
    { label, hint, error, options, className, id, required, ...rest },
    ref,
) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <div className="relative">
                <select ref={ref} id={fieldId} required={required} {...describe(fieldId, error, hint)} className={cn(controlClass, 'appearance-none pe-9', className)} {...rest}>
                    {options.map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </select>
                <ChevronDown className="pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
            </div>
        </Field>
    );
});

export interface TextareaProps extends TextareaHTMLAttributes<HTMLTextAreaElement>, FieldMeta {}

export const Textarea = forwardRef<HTMLTextAreaElement, TextareaProps>(function Textarea({ label, hint, error, className, id, required, rows = 3, ...rest }, ref) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <textarea ref={ref} id={fieldId} rows={rows} required={required} {...describe(fieldId, error, hint)} className={cn(controlClass, 'h-auto min-h-20 py-2 leading-snug', className)} {...rest} />
        </Field>
    );
});

export interface CheckboxProps extends Omit<InputHTMLAttributes<HTMLInputElement>, 'type'> {
    label: string;
    hint?: string;
    error?: string;
}

export const Checkbox = forwardRef<HTMLInputElement, CheckboxProps>(function Checkbox({ label, hint, error, className, id, ...rest }, ref) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <div className={cn('flex flex-col gap-1', className)}>
            <label htmlFor={fieldId} className="inline-flex min-h-6 cursor-pointer items-center gap-2.5 text-sm text-ink">
                <input ref={ref} id={fieldId} type="checkbox" {...describe(fieldId, error, hint)} className="size-[18px] shrink-0 cursor-pointer rounded-[5px] accent-[var(--accent)]" {...rest} />
                {label}
            </label>
            {error ? (
                <p id={`${fieldId}-error`} role="alert" className="ms-7 text-xs text-danger">
                    {error}
                </p>
            ) : hint ? (
                <p id={`${fieldId}-hint`} className="ms-7 text-xs text-ink-3">
                    {hint}
                </p>
            ) : null}
        </div>
    );
});

export function Switch({ checked, onChange, label, disabled, 'data-testid': testId }: { checked: boolean; onChange: (v: boolean) => void; label: string; disabled?: boolean; 'data-testid'?: string }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            data-testid={testId}
            disabled={disabled}
            onClick={() => onChange(!checked)}
            className={cn('relative inline-flex h-6 w-10 shrink-0 items-center rounded-full transition disabled:opacity-50', checked ? 'bg-accent' : 'bg-[var(--border-strong)]')}
        >
            <span className={cn('inline-block size-5 rounded-full bg-white shadow transition-transform', checked ? 'translate-x-[18px] rtl:-translate-x-[18px]' : 'translate-x-0.5 rtl:-translate-x-0.5')} />
        </button>
    );
}
