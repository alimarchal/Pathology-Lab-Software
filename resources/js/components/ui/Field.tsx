import { forwardRef, useId, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes } from 'react';
import { ChevronDown } from 'lucide-react';
import { cn } from '@/lib/cn';

const control =
    'h-10 w-full rounded-[10px] bg-surface px-3 text-sm text-ink placeholder:text-ink-3 shadow-[0_0_0_1px_var(--border-strong)] transition focus:shadow-[0_0_0_1px_var(--accent),var(--ring)] disabled:opacity-50 aria-[invalid=true]:shadow-[0_0_0_1px_var(--danger)]';

interface FieldShellProps {
    label: string;
    hint?: string;
    error?: string;
    id: string;
    children: ReactNode;
}

function FieldShell({ label, hint, error, id, children }: FieldShellProps) {
    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={id} className="text-[13px] font-medium text-ink-2">
                {label}
            </label>
            {children}
            {error ? (
                <p role="alert" className="text-xs text-danger">
                    {error}
                </p>
            ) : hint ? (
                <p className="text-xs text-ink-3">{hint}</p>
            ) : null}
        </div>
    );
}

export interface InputProps extends InputHTMLAttributes<HTMLInputElement> {
    label: string;
    hint?: string;
    error?: string;
}

export const Input = forwardRef<HTMLInputElement, InputProps>(function Input({ label, hint, error, className, id, ...rest }, ref) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <FieldShell label={label} hint={hint} error={error} id={fieldId}>
            <input ref={ref} id={fieldId} aria-invalid={error ? true : undefined} className={cn(control, className)} {...rest} />
        </FieldShell>
    );
});

export interface SelectProps extends SelectHTMLAttributes<HTMLSelectElement> {
    label: string;
    hint?: string;
    error?: string;
    options: ReadonlyArray<{ value: string; label: string }>;
}

export const Select = forwardRef<HTMLSelectElement, SelectProps>(function Select(
    { label, hint, error, options, className, id, ...rest },
    ref,
) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <FieldShell label={label} hint={hint} error={error} id={fieldId}>
            <div className="relative">
                <select
                    ref={ref}
                    id={fieldId}
                    aria-invalid={error ? true : undefined}
                    className={cn(control, 'appearance-none pr-9', className)}
                    {...rest}
                >
                    {options.map((o) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </select>
                <ChevronDown className="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
            </div>
        </FieldShell>
    );
});
