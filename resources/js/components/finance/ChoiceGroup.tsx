import { useId, type ReactNode } from 'react';
import { cn } from '@/lib/cn';

export interface Choice<V extends string> {
    value: V;
    label: string;
    icon?: ReactNode;
    hint?: string;
}

/**
 * Big, plain "pick one" buttons built on real radio inputs: arrow keys move between them, Tab leaves the group, screen readers say
 * "x of n". Used instead of a dropdown wherever there are only a handful of choices.
 */
export function ChoiceGroup<V extends string>({ label, value, onChange, choices, error, required, columns = 'auto' }: {
    label: string;
    value: V | '';
    onChange: (v: V) => void;
    choices: ReadonlyArray<Choice<V>>;
    error?: string;
    required?: boolean;
    columns?: 'auto' | 2 | 3;
}) {
    const name = useId();
    return (
        <fieldset className="flex flex-col gap-1.5">
            <legend className="mb-1.5 text-[13px] font-medium text-ink-2">
                {label}
                {required ? <span className="ms-0.5 text-danger" aria-hidden>*</span> : null}
            </legend>
            <div className={cn('grid gap-2', columns === 'auto' && 'grid-cols-2 sm:grid-cols-3', columns === 2 && 'grid-cols-1 sm:grid-cols-2', columns === 3 && 'grid-cols-3')}>
                {choices.map((c) => (
                    <label
                        key={c.value}
                        className={cn(
                            'flex min-h-12 cursor-pointer items-center gap-2.5 rounded-xl bg-surface px-3.5 py-2 text-[15px] text-ink shadow-[0_0_0_1px_var(--border-strong)] transition hover:bg-hover',
                            'has-[:checked]:bg-accent-soft has-[:checked]:text-accent has-[:checked]:shadow-[0_0_0_2px_var(--accent)] has-[:focus-visible]:shadow-[0_0_0_2px_var(--accent),var(--ring)]',
                        )}
                    >
                        <input type="radio" name={name} value={c.value} checked={value === c.value} onChange={() => onChange(c.value)} className="sr-only" />
                        {c.icon ? <span className="shrink-0" aria-hidden>{c.icon}</span> : null}
                        <span className="min-w-0 leading-tight">
                            <span className="block font-medium">{c.label}</span>
                            {c.hint ? <span className="block text-[12px] font-normal text-ink-3">{c.hint}</span> : null}
                        </span>
                    </label>
                ))}
            </div>
            {error ? <p role="alert" className="text-xs text-danger">{error}</p> : null}
        </fieldset>
    );
}
