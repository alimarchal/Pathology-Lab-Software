import { useRef, type KeyboardEvent } from 'react';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { Slot } from '@/types/appointments';

interface Props {
    slots: ReadonlyArray<Slot>;
    value: string;
    onChange: (start: string) => void;
    /** A user with appointments.override may pick a full slot (the server then asks for a reason). */
    allowFull?: boolean;
    closed?: string | null;
    loading?: boolean;
    label: string;
}

/** Slot chips as ONE radio group: Tab enters it, arrows move, Enter/Space picks. Full or past slots are disabled and say why. */
export function SlotPicker({ slots, value, onChange, allowFull, closed, loading, label }: Props) {
    const { t } = useI18n();
    const box = useRef<HTMLDivElement>(null);

    if (closed) return <p role="status" className="rounded-xl bg-warning-soft px-3 py-2.5 text-[13px] text-warning" data-testid="slot-closed">{t('apt.slot.closed', { reason: closed })}</p>;
    if (loading && slots.length === 0) return <p className="text-[13px] text-ink-3">{t('common.loading')}</p>;
    if (slots.length === 0) return <p className="rounded-xl bg-surface-2 px-3 py-2.5 text-[13px] text-ink-2" data-testid="slot-none">{t('apt.slot.none')}</p>;

    const usable = (s: Slot) => !s.past && (s.open > 0 || Boolean(allowFull));
    const current = slots.find((s) => s.start === value && usable(s)) ?? slots.find(usable);

    const move = (e: KeyboardEvent<HTMLDivElement>) => {
        const keys: Record<string, number> = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 };
        const step = keys[e.key];
        if (step === undefined) return;
        e.preventDefault();
        const enabled = Array.from(box.current?.querySelectorAll<HTMLButtonElement>('button:not([disabled])') ?? []);
        const at = enabled.indexOf(document.activeElement as HTMLButtonElement);
        const next = enabled[Math.max(0, Math.min(enabled.length - 1, at + (e.key === 'ArrowDown' || e.key === 'ArrowUp' ? step * 4 : step)))];
        next?.focus();
        if (next?.dataset.start) onChange(next.dataset.start);
    };

    return (
        <div ref={box} role="radiogroup" aria-label={label} onKeyDown={move} className="grid grid-cols-4 gap-1.5 sm:grid-cols-5" data-testid="slot-grid">
            {slots.map((s) => {
                const on = current?.start === s.start && s.start === value;
                const full = s.open === 0;
                return (
                    <button
                        key={s.start}
                        type="button"
                        role="radio"
                        aria-checked={on}
                        data-start={s.start}
                        data-open={s.open}
                        disabled={!usable(s)}
                        tabIndex={on || (!value && current?.start === s.start) ? 0 : -1}
                        onClick={() => onChange(s.start)}
                        className={cn(
                            'flex h-11 flex-col items-center justify-center rounded-[10px] text-[13px] font-medium tabular-nums transition focus-visible:outline-2 focus-visible:outline-accent',
                            on ? 'bg-accent-solid text-white shadow-sm' : 'bg-surface text-ink ring-1 ring-line hover:bg-hover',
                            full && !on && 'text-ink-3',
                            'disabled:pointer-events-none disabled:opacity-40',
                        )}
                    >
                        <span dir="ltr">{s.start}</span>
                        <span className={cn('text-[10px] leading-none', on ? 'text-white/80' : 'text-ink-3')}>{s.past ? t('apt.slot.past') : full ? t('apt.slot.full') : s.capacity > 1 ? t('apt.slot.left', { n: s.open }) : t('apt.slot.free')}</span>
                    </button>
                );
            })}
        </div>
    );
}
