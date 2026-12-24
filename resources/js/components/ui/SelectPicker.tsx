import { Children, Fragment, forwardRef, isValidElement, useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ChangeEvent, type CSSProperties, type KeyboardEvent, type ReactNode, type RefObject, type SelectHTMLAttributes } from 'react';
import { createPortal } from 'react-dom';
import { Check, ChevronDown, Search } from 'lucide-react';
import { Field, controlClass, describe, type FieldMeta } from './Field';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

export interface SelectOption {
    value: string;
    label: string;
    disabled?: boolean;
}

const GAP = 6;
const PANEL_MAX = 340;
const normalise = (s: string) => s.toLocaleLowerCase().normalize('NFKD').replace(/\p{M}/gu, '');

/**
 * Fixed position of a list that belongs to a field. The list is rendered in <body>, so dialogs, cards and scrolling tables never clip it;
 * it goes above the field when there is no room below, stays inside the screen and follows the field while the page scrolls.
 */
export function useAnchoredPanel(anchor: RefObject<HTMLElement | null>, open: boolean, minWidth = 220): CSSProperties {
    const [box, setBox] = useState<CSSProperties>({ opacity: 0 }); // not visibility: a hidden search box cannot take the focus
    const place = useCallback(() => {
        const r = anchor.current?.getBoundingClientRect();
        if (!r) return;
        const below = window.innerHeight - r.bottom - GAP * 2;
        const above = r.top - GAP * 2;
        const up = below < 240 && above > below;
        const width = Math.min(Math.max(r.width, minWidth), window.innerWidth - 16);
        const rtl = document.documentElement.dir === 'rtl';
        const left = Math.max(8, Math.min(rtl ? r.right - width : r.left, window.innerWidth - width - 8));
        setBox({ left, width, maxHeight: Math.min(PANEL_MAX, Math.max(160, up ? above : below)), ...(up ? { bottom: window.innerHeight - r.top + GAP } : { top: r.bottom + GAP }) });
    }, [anchor, minWidth]);
    useLayoutEffect(() => {
        if (!open) return;
        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
        return () => {
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('resize', place);
        };
    }, [open, place]);
    return box;
}

interface PickerProps {
    id: string;
    /** Accessible name of the list. */
    label: string;
    value: string;
    options: ReadonlyArray<SelectOption>;
    onPick: (value: string) => void;
    /** Several values may be chosen: `onPick` toggles one and the list stays open. */
    chosen?: ReadonlyArray<string>;
    /** Text on the button while nothing is chosen. */
    placeholder?: string;
    disabled?: boolean;
    required?: boolean;
    name?: string;
    className?: string;
    /** Extra attributes for the button (aria-*, data-*, title). */
    triggerProps?: Record<string, unknown>;
}

/**
 * The searchable dropdown of the kit ("Select2" behaviour, the same as in the IMS app): a button that opens a list with a search box on top.
 * Keyboard: Enter / Space / Down (or just typing) opens; arrows, Home / End move; Enter picks; Escape closes only the list.
 */
const SelectPicker = forwardRef<HTMLButtonElement, PickerProps>(function SelectPicker({ id, label, value, options, onPick, chosen, placeholder, disabled, required, name, className, triggerProps }, ref) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [text, setText] = useState('');
    const [active, setActive] = useState(0);
    const trigger = useRef<HTMLButtonElement | null>(null);
    const panel = useRef<HTMLDivElement>(null);
    const list = useRef<HTMLUListElement>(null);
    const box = useAnchoredPanel(trigger, open);
    const listId = `${id}-list`;
    const isOn = (o: SelectOption) => (chosen ? chosen.includes(o.value) : o.value === value);
    const caption = options.filter(isOn).map((o) => o.label).join(', ');
    const shown = useMemo(() => {
        const q = normalise(text.trim());
        return q === '' ? options : options.filter((o) => normalise(o.label).includes(q));
    }, [options, text]);

    const show = (initial = '') => {
        if (disabled) return;
        setText(initial);
        setActive(initial ? 0 : Math.max(0, options.findIndex((o) => o.value === value)));
        setOpen(true);
    };
    const close = useCallback((refocus = true) => {
        setOpen(false);
        setText('');
        if (refocus) trigger.current?.focus({ preventScroll: true });
    }, []);
    const pick = (o: SelectOption | undefined) => {
        if (!o || o.disabled) return;
        if (chosen) return onPick(o.value);
        if (o.value !== value) onPick(o.value);
        close();
    };

    useEffect(() => {
        if (!open) return;
        const outside = (e: PointerEvent) => {
            const n = e.target as Node;
            if (!panel.current?.contains(n) && !trigger.current?.contains(n)) close(false);
        };
        document.addEventListener('pointerdown', outside, true);
        return () => document.removeEventListener('pointerdown', outside, true);
    }, [open, close]);

    useLayoutEffect(() => {
        if (open) list.current?.querySelector('[data-active=true]')?.scrollIntoView({ block: 'nearest' });
    }, [open, active, shown]);

    const onTriggerKey = (e: KeyboardEvent<HTMLButtonElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            show();
        } else if (e.key.length === 1 && e.key !== ' ' && !e.ctrlKey && !e.metaKey && !e.altKey) {
            e.preventDefault();
            show(e.key);
        }
    };
    const onSearchKey = (e: KeyboardEvent<HTMLInputElement>) => {
        const last = Math.max(0, shown.length - 1);
        const go = (i: number) => { e.preventDefault(); setActive(i); };
        if (e.key === 'ArrowDown') go(Math.min(active + 1, last));
        else if (e.key === 'ArrowUp') go(Math.max(active - 1, 0));
        else if (e.key === 'Home') go(0);
        else if (e.key === 'End') go(last);
        else if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); pick(shown[active]); }
        else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); }
        else if (e.key === 'Tab') { e.preventDefault(); close(); }
    };

    return (
        <div className={cn('relative min-w-0', /!w-/.test(className ?? '') && 'inline-block max-w-full shrink-0')}>
            <button
                {...triggerProps}
                ref={(el) => {
                    trigger.current = el;
                    if (typeof ref === 'function') ref(el);
                    else if (ref) ref.current = el;
                }}
                id={id}
                type="button"
                role="combobox"
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={open ? listId : undefined}
                aria-required={required || undefined}
                data-value={value}
                disabled={disabled}
                onClick={() => (open ? close() : show())}
                onKeyDown={onTriggerKey}
                className={cn(controlClass, 'block truncate text-start', className, '!pe-9')}
            >
                {caption || placeholder || t('combo.choose')}
            </button>
            <ChevronDown className={cn('pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2 text-ink-3 transition-transform', open && 'rotate-180')} aria-hidden />
            {name ? <input type="hidden" name={name} value={value} /> : null}
            {open ? createPortal(
                <div ref={panel} style={box} data-select-panel className="no-print glass glass-panel anim-pop fixed z-[90] flex flex-col overflow-hidden rounded-[14px] shadow-[var(--shadow-lg)]">
                    <div className="relative shrink-0 border-b border-line p-1.5">
                        <Search className="pointer-events-none absolute start-4 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                        <input
                            autoFocus
                            role="searchbox"
                            aria-label={`${t('list.search')}: ${label}`}
                            aria-controls={listId}
                            aria-activedescendant={shown[active] ? `${id}-o-${active}` : undefined}
                            autoComplete="off"
                            value={text}
                            placeholder={t('list.search')}
                            onChange={(e) => { setText(e.target.value); setActive(0); }}
                            onKeyDown={onSearchKey}
                            className="h-9 w-full rounded-[9px] bg-transparent ps-9 pe-3 text-sm text-ink outline-none placeholder:text-ink-3 focus-visible:!shadow-none max-md:h-10 max-md:text-[16px]"
                        />
                    </div>
                    {shown.length === 0 ? <p id={listId} role="status" className="px-4 py-3 text-[13px] text-ink-3">{t('async.none')}</p> : (
                        <ul ref={list} id={listId} role="listbox" aria-label={label} aria-multiselectable={chosen ? true : undefined} tabIndex={-1} className="min-h-0 flex-1 overflow-y-auto overscroll-contain p-1.5">
                            {shown.map((o, i) => (
                                <li
                                    key={o.value}
                                    id={`${id}-o-${i}`}
                                    role="option"
                                    aria-selected={isOn(o)}
                                    aria-disabled={o.disabled || undefined}
                                    data-active={i === active}
                                    data-value={o.value}
                                    onMouseMove={() => setActive(i)}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => pick(o)}
                                    className={cn('flex min-h-9 cursor-pointer items-center gap-2.5 rounded-[9px] px-3 py-1.5 text-sm max-md:min-h-11', i === active ? 'bg-accent-solid text-white' : 'text-ink', o.disabled && 'cursor-not-allowed opacity-45')}
                                >
                                    <span className="min-w-0 flex-1 break-words">{o.label}</span>
                                    {isOn(o) ? <Check className="size-4 shrink-0" aria-hidden /> : null}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>,
                document.body,
            ) : null}
        </div>
    );
});

type NativeProps = Omit<SelectHTMLAttributes<HTMLSelectElement>, 'value' | 'defaultValue' | 'multiple' | 'size'> & { value?: string | number | null };

/** The change event the callers of a native <select> expect: only `target.value`, `name` and `id` are filled. */
const change = (value: string, id: string, name?: string) => ({ target: { value, name, id }, currentTarget: { value, name, id } }) as unknown as ChangeEvent<HTMLSelectElement>;

export interface SelectProps extends NativeProps, FieldMeta {
    options: ReadonlyArray<SelectOption>;
}

/** Labelled searchable dropdown. Keeps the contract of a native select: `value` + `onChange(e)` with `e.target.value`. */
export const Select = forwardRef<HTMLButtonElement, SelectProps>(function Select({ label, hint, error, options, className, id, required, value, onChange, disabled, name, children: _children, ...rest }, ref) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <SelectPicker ref={ref} id={fieldId} label={label} value={String(value ?? options[0]?.value ?? '')} options={options} disabled={disabled} required={required} name={name} className={className}
                triggerProps={{ ...rest, ...describe(fieldId, error, hint) }} onPick={(v) => onChange?.(change(v, fieldId, name))} />
        </Field>
    );
});

interface MultiSelectProps extends FieldMeta {
    id?: string;
    value: ReadonlyArray<string>;
    onChange: (value: string[]) => void;
    options: ReadonlyArray<SelectOption>;
    placeholder?: string;
}

/** The dropdown for several values: the list stays open, chosen values carry a tick. */
export function MultiSelect({ label, hint, error, required, id, value, onChange, options, placeholder }: MultiSelectProps) {
    const auto = useId();
    const fieldId = id ?? auto;
    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <SelectPicker id={fieldId} label={label} value={value.join(',')} chosen={value} options={options} placeholder={placeholder} triggerProps={describe(fieldId, error, hint)}
                onPick={(v) => onChange(value.includes(v) ? value.filter((x) => x !== v) : [...value, v])} />
        </Field>
    );
}

const textOf = (n: ReactNode): string => Children.toArray(n).map((c) => (typeof c === 'string' || typeof c === 'number' ? String(c) : isValidElement<{ children?: ReactNode }>(c) ? textOf(c.props.children) : '')).join('');

function readOptions(children: ReactNode): SelectOption[] {
    return Children.toArray(children).flatMap((c) => {
        if (!isValidElement<{ value?: string | number; disabled?: boolean; children?: ReactNode }>(c)) return [];
        if (c.type === Fragment) return readOptions(c.props.children);
        const label = textOf(c.props.children);
        return [{ value: String(c.props.value ?? label), label, disabled: c.props.disabled }];
    });
}

/** The same dropdown without a label of its own (table cells, setting rows, toolbars); written like a native select, with <option> children. */
export function SelectBox({ children, className, id, value, onChange, disabled, name, required, ...rest }: NativeProps & { 'data-testid'?: string }) {
    const auto = useId();
    const fieldId = id ?? auto;
    const options = readOptions(children);
    return (
        <SelectPicker id={fieldId} label={rest['aria-label'] ?? ''} value={String(value ?? options[0]?.value ?? '')} options={options} disabled={disabled} required={required} name={name} className={className}
            triggerProps={rest} onPick={(v) => onChange?.(change(v, fieldId, name))} />
    );
}
