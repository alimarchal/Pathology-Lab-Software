import { cn } from '@/lib/cn';

export interface SegmentOption<V extends string> {
    value: V;
    label: string;
}

/** Small pill switcher (radio semantics): period pickers and similar either-or choices. Arrow keys move between options. */
export function Segmented<V extends string>({ value, onChange, options, label, className }: { value: V; onChange: (v: V) => void; options: ReadonlyArray<SegmentOption<V>>; label: string; className?: string }) {
    const move = (i: number, step: number) => {
        const next = options[(i + step + options.length) % options.length];
        if (next) onChange(next.value);
    };
    return (
        <div role="radiogroup" aria-label={label} className={cn('inline-flex min-w-0 max-w-full flex-wrap gap-0.5 rounded-[10px] bg-active p-0.5', className)}>
            {options.map((o, i) => {
                const on = o.value === value;
                return (
                    <button
                        key={o.value}
                        type="button"
                        role="radio"
                        aria-checked={on}
                        tabIndex={on ? 0 : -1}
                        onClick={() => onChange(o.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { e.preventDefault(); move(i, e.key === 'ArrowRight' && document.dir === 'rtl' ? -1 : 1); }
                            if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') { e.preventDefault(); move(i, e.key === 'ArrowLeft' && document.dir === 'rtl' ? 1 : -1); }
                        }}
                        className={cn('h-8 shrink-0 rounded-[8px] px-3 text-[13px] whitespace-nowrap font-medium transition', on ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}
                    >
                        {o.label}
                    </button>
                );
            })}
        </div>
    );
}
