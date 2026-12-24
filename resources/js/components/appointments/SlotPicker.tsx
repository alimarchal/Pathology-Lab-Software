import { useRef, type KeyboardEvent } from 'react';
import { dayLabel, shiftDay, today } from '@/lib/appointments';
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

    const shown = slots.some(usable) ? slots.filter((s) => !s.past) : slots; // hours that are over only take room
    const parts = [
        { key: 'apt.slot.morning', slots: shown.filter((s) => s.start < '12:00') },
        { key: 'apt.slot.afternoon', slots: shown.filter((s) => s.start >= '12:00' && s.start < '17:00') },
        { key: 'apt.slot.evening', slots: shown.filter((s) => s.start >= '17:00') },
    ] as const;

    return (
        <div ref={box} role="radiogroup" aria-label={label} onKeyDown={move} aria-busy={loading || undefined} className={cn('flex flex-col gap-5 transition-opacity', loading && 'pointer-events-none opacity-50')} data-testid="slot-grid">
            {parts.filter((p) => p.slots.length > 0).map((p) => (
                <div key={p.key} role="presentation">
                    <p className="mb-2 text-[13px] font-semibold text-ink-2">{t(p.key)}</p>
                    <div role="presentation" className="grid grid-cols-[repeat(auto-fill,minmax(5rem,1fr))] gap-2">
                        {p.slots.map((s) => {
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
                                        'flex h-12 flex-col items-center justify-center gap-0.5 rounded-[12px] rtl:pt-1 rtl:pb-2.5 text-[14px] font-semibold tabular-nums transition focus-visible:outline-2 focus-visible:outline-accent',
                                        on ? 'bg-accent-solid text-white shadow-sm' : 'bg-surface text-ink ring-1 ring-line hover:bg-hover',
                                        full && !on && 'text-ink-3',
                                        'disabled:pointer-events-none disabled:opacity-40',
                                    )}
                                >
                                    <span dir="ltr">{s.start}</span>
                                    <span className={cn('text-[11px] leading-none font-medium rtl:leading-normal', on ? 'text-white' : 'text-ink-3')}>{s.past ? t('apt.slot.past') : full ? t('apt.slot.full') : s.capacity > 1 ? t('apt.slot.left', { n: s.open }) : t('apt.slot.free')}</span>
                                </button>
                            );
                        })}
                    </div>
                </div>
            ))}
        </div>
    );
}

/** The next seven days as buttons; a later date (picked in the date box) moves the strip to that week. */
export function DayStrip({ value, onChange }: { value: string; onChange: (date: string) => void }) {
    const { t, locale } = useI18n();
    const now = today();
    const last = shiftDay(now, 6);
    const start = value >= now && value <= last ? now : shiftDay(value, -3) < now ? now : shiftDay(value, -3);
    const part = (iso: string, o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(locale === 'ur' ? 'ur-PK' : 'en-GB', o).format(new Date(`${iso}T00:00:00`));
    return (
        <div role="group" aria-label={t('apt.days')} className="grid grid-cols-7 gap-1.5 md:gap-2" data-testid="day-strip">
            {Array.from({ length: 7 }, (_, i) => shiftDay(start, i)).map((d) => {
                const on = d === value;
                return (
                    <button key={d} type="button" aria-pressed={on} title={d === now ? t('apt.today') : d === shiftDay(now, 1) ? t('apt.tomorrow') : dayLabel(d)} data-date={d} onClick={() => onChange(d)}
                        className={cn('flex min-w-0 flex-col items-center rounded-[12px] py-1.5 transition md:py-2.5', on ? 'bg-accent-solid text-white shadow-sm' : 'bg-surface text-ink ring-1 ring-line hover:bg-hover')}>
                        <span className={cn('max-w-full truncate text-[11px] font-medium', on ? 'text-white' : 'text-ink-3')}>{part(d, { weekday: 'short' })}</span>
                        <span className="text-[17px] leading-tight font-bold md:text-[20px] tabular-nums">{Number(d.slice(8))}</span>
                        <span className={cn('max-w-full truncate text-[11px]', on ? 'text-white' : 'text-ink-3')}>{part(d, { month: 'short' })}</span>
                    </button>
                );
            })}
        </div>
    );
}
