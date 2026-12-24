import { forwardRef, useEffect, useId, useImperativeHandle, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { accountName, type Account } from '@/lib/accounting';
import { cn } from '@/lib/cn';
import { controlClass, useAnchoredPanel } from '@/components/ui';
import { useI18n } from '@/lib/i18n';

interface Props {
    accounts: ReadonlyArray<Account>;
    value: string;
    onChange: (id: string) => void;
    label: string;
    error?: string;
    onEnter?: () => void;
}

export interface ComboHandle {
    focus: () => void;
}

/**
 * Keyboard-first account picker for journal lines: type a code or part of a name, arrows move, Enter/Tab accepts.
 * The whole posting chart is loaded once, so filtering is instant and works offline-fast on old lab PCs.
 */
export const AccountCombo = forwardRef<ComboHandle, Props>(function AccountCombo({ accounts, value, onChange, label, error, onEnter }, ref) {
    const { t } = useI18n();
    const id = useId();
    const input = useRef<HTMLInputElement>(null);
    const selected = accounts.find((a) => a.id === value) ?? null;
    const [text, setText] = useState(selected ? `${selected.code}  ${accountName(selected)}` : '');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const box = useAnchoredPanel(input, open, 440);
    useImperativeHandle(ref, () => ({ focus: () => input.current?.focus() }));

    useEffect(() => {
        setText(selected ? `${selected.code}  ${accountName(selected)}` : '');
    }, [selected?.id]); // eslint-disable-line react-hooks/exhaustive-deps

    const matches = useMemo(() => {
        const q = text.trim().toLowerCase();
        if (!q || (selected && text === `${selected.code}  ${accountName(selected)}`)) return accounts.slice(0, 50);
        return accounts.filter((a) => a.code.toLowerCase().startsWith(q) || a.name.toLowerCase().includes(q) || (a.name_ur ?? '').includes(q) || a.code.toLowerCase().includes(q)).slice(0, 50);
    }, [accounts, text, selected]);

    const pick = (a: Account): void => {
        onChange(a.id);
        setText(`${a.code}  ${accountName(a)}`);
        setOpen(false);
    };

    const settle = (): void => {
        // leaving the field: accept an exact code or a single remaining match, otherwise restore the previous choice
        const q = text.trim().toLowerCase();
        const exact = accounts.find((a) => a.code.toLowerCase() === q);
        if (exact) return pick(exact);
        if (q && matches.length === 1 && matches[0]) return pick(matches[0]);
        if (selected) setText(`${selected.code}  ${accountName(selected)}`);
        else if (q) setText('');
        setOpen(false);
    };

    return (
        <div className="relative">
            <input
                ref={input}
                id={id}
                role="combobox"
                aria-label={label}
                aria-expanded={open}
                aria-controls={`${id}-list`}
                aria-autocomplete="list"
                aria-activedescendant={open && matches[active] ? `${id}-o${active}` : undefined}
                aria-invalid={error ? true : undefined}
                autoComplete="off"
                value={text}
                placeholder={t('acc.entry.accountPh')}
                onFocus={(e) => { e.currentTarget.select(); setOpen(true); }}
                onChange={(e) => { setText(e.target.value); setOpen(true); setActive(0); if (value) onChange(''); }}
                onBlur={settle}
                onKeyDown={(e) => {
                    if (e.key === 'ArrowDown') { e.preventDefault(); setOpen(true); setActive((i) => Math.min(i + 1, matches.length - 1)); }
                    else if (e.key === 'ArrowUp') { e.preventDefault(); setActive((i) => Math.max(i - 1, 0)); }
                    else if (e.key === 'Enter') {
                        if (open && matches[active] && matches[active].id !== value) { e.preventDefault(); pick(matches[active]); }
                        else onEnter?.();
                    } else if (e.key === 'Escape' && open) { e.stopPropagation(); setOpen(false); }
                }}
                className={cn(controlClass, 'h-9 min-w-0')}
            />
            {open && matches.length ? createPortal(
                <ul id={`${id}-list`} style={box} data-select-panel role="listbox" aria-label={label} className="no-print fixed z-[90] overflow-auto glass glass-panel rounded-[14px] p-1 shadow-[var(--shadow-lg)]">
                    {matches.map((a, i) => (
                        <li
                            key={a.id}
                            id={`${id}-o${i}`}
                            role="option"
                            aria-selected={i === active}
                            onMouseDown={(e) => { e.preventDefault(); pick(a); }}
                            onMouseMove={(e) => { if (e.movementX !== 0 || e.movementY !== 0) setActive(i); /* not when the list changes under a resting mouse */ }}
                            className={cn('flex cursor-pointer items-center gap-3 rounded-lg px-3 py-1.5 text-sm', i === active ? 'bg-accent-solid text-white' : 'text-ink')}
                        >
                            <bdi dir="ltr" className={cn('font-mono text-[12px]', i === active ? 'text-white' : 'text-ink-3')}>{a.code}</bdi>
                            <span className="min-w-0 flex-1 truncate">{accountName(a)}</span>
                        </li>
                    ))}
                </ul>,
                document.body,
            ) : null}
            {error ? <p role="alert" className="mt-1 text-xs text-danger">{error}</p> : null}
        </div>
    );
});
