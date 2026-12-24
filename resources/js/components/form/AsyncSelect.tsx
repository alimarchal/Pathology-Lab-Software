import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';
import { createPortal } from 'react-dom';
import { Loader2, Search, X } from 'lucide-react';
import { Field, controlClass, describe, useAnchoredPanel } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

export interface AsyncOption {
    value: string;
    label: string;
    description?: string;
}

export type AsyncLoader = (query: string, signal: AbortSignal) => Promise<AsyncOption[]>;

/** Build a loader for any `GET url?q=term` endpoint. `map` converts one response row to an option. */
export function endpointLoader<R>(url: string, map: (row: R) => AsyncOption, opts: { param?: string; limit?: number } = {}): AsyncLoader {
    return async (q, signal) => {
        const res = await api.get<{ data: R[] }>(url, { [opts.param ?? 'q']: q, limit: opts.limit ?? 15 }, signal);
        return res.data.map(map);
    };
}

interface PatientBrief {
    id: string;
    mrn: string;
    name: string;
    sex: string | null;
    dob: string | null;
}

/** /lab/patients/search (name trigram or exact phone / CNIC / MRN). */
export const patientLoader: AsyncLoader = endpointLoader<PatientBrief>('/lab/patients/search', (p) => ({
    value: p.id,
    label: p.name,
    description: [p.mrn, p.sex, p.dob].filter(Boolean).join(' · '),
}));

/** Referrer / test typeaheads. The backend search endpoints for these are not built yet; URLs follow the patients convention. */
export const referrerLoader: AsyncLoader = endpointLoader<{ id: string; name: string; type?: string }>('/lab/referrers/search', (r) => ({ value: r.id, label: r.name, description: r.type }));
export const testLoader: AsyncLoader = endpointLoader<{ id: string; code: string; name: string }>('/lab/tests/search', (r) => ({ value: r.id, label: r.name, description: r.code }));

interface Props {
    label: string;
    value: AsyncOption | null;
    onChange: (option: AsyncOption | null) => void;
    loader: AsyncLoader;
    placeholder?: string;
    hint?: string;
    error?: string;
    required?: boolean;
    disabled?: boolean;
    minChars?: number;
    id?: string;
    /** Footer action in the result list, e.g. "Register new patient". */
    footerAction?: { label: string; onClick: () => void };
}

/** Accessible typeahead (combobox + listbox). Debounced, cancels stale requests, shows loading/empty/error rows. */
export function AsyncSelect({ label, value, onChange, loader, placeholder, hint, error, required, disabled, minChars = 2, id, footerAction }: Props) {
    const { t } = useI18n();
    const auto = useId();
    const fieldId = id ?? auto;
    const listId = `${fieldId}-list`;
    const [text, setText] = useState('');
    const [open, setOpen] = useState(false);
    const [options, setOptions] = useState<AsyncOption[]>([]);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const [active, setActive] = useState(0);
    const root = useRef<HTMLDivElement>(null);
    const panel = useRef<HTMLElement | null>(null);
    const box = useAnchoredPanel(root, open);

    useEffect(() => {
        if (!open || text.trim().length < minChars) {
            setOptions([]);
            setBusy(false);
            return;
        }
        const ac = new AbortController();
        setBusy(true);
        const timer = window.setTimeout(() => {
            loader(text.trim(), ac.signal)
                .then((o) => {
                    setOptions(o);
                    setFailed(false);
                    setActive(0);
                    setBusy(false);
                })
                .catch((e: unknown) => {
                    if (e instanceof DOMException && e.name === 'AbortError') return;
                    setFailed(true);
                    setBusy(false);
                });
        }, 250);
        return () => {
            window.clearTimeout(timer);
            ac.abort();
        };
    }, [text, open, loader, minChars]);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: PointerEvent) => {
            if (!root.current?.contains(e.target as Node) && !panel.current?.contains(e.target as Node)) setOpen(false);
        };
        document.addEventListener('pointerdown', onDown);
        return () => document.removeEventListener('pointerdown', onDown);
    }, [open]);

    const choose = (o: AsyncOption) => {
        onChange(o);
        setText('');
        setOpen(false);
    };

    const onKey = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setOpen(true);
            setActive((i) => Math.min(i + 1, options.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setActive((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter' && open && options[active]) {
            e.preventDefault();
            choose(options[active]);
        } else if (e.key === 'Escape' && open) {
            e.stopPropagation();
            setOpen(false);
        }
    };

    const tooShort = text.trim().length < minChars;

    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <div ref={root} className="relative">
                {value ? (
                    <div className={cn(controlClass, 'flex items-center gap-2')}>
                        <span className="min-w-0 flex-1 truncate" data-testid="async-selected">
                            {value.label}
                            {value.description ? <span className="ms-2 text-xs text-ink-3">{value.description}</span> : null}
                        </span>
                        <button type="button" disabled={disabled} onClick={() => onChange(null)} aria-label={t('common.clear')} className="grid size-6 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-ink">
                            <X className="size-3.5" aria-hidden />
                        </button>
                    </div>
                ) : (
                    <>
                        <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                        <input
                            id={fieldId}
                            role="combobox"
                            aria-expanded={open}
                            aria-controls={listId}
                            aria-autocomplete="list"
                            aria-activedescendant={open && options[active] ? `${fieldId}-opt-${active}` : undefined}
                            autoComplete="off"
                            disabled={disabled}
                            required={required}
                            placeholder={placeholder ?? t('async.placeholder')}
                            value={text}
                            onChange={(e) => {
                                setText(e.target.value);
                                setOpen(true);
                            }}
                            onFocus={() => setOpen(true)}
                            onKeyDown={onKey}
                            {...describe(fieldId, error, hint)}
                            className={cn(controlClass, 'ps-9')}
                        />
                        {busy ? <Loader2 className="absolute end-3 top-1/2 size-4 -translate-y-1/2 animate-spin text-ink-3" aria-hidden /> : null}
                        {open && options.length === 0 ? createPortal(
                            // no options: a plain status panel (a listbox must contain options, axe aria-required-children)
                            <div ref={(el) => { panel.current = el; }} style={box} data-select-panel id={listId} role="status" className="no-print glass glass-panel anim-pop fixed z-[90] overflow-auto rounded-[14px] p-1 shadow-[var(--shadow-lg)]">
                                {tooShort ? (
                                    <p className="px-3 py-2.5 text-[13px] text-ink-3">{t('async.minChars', { n: minChars })}</p>
                                ) : failed ? (
                                    <p className="px-3 py-2.5 text-[13px] text-danger">{t('common.loadError')}</p>
                                ) : !busy ? (
                                    <p className="px-3 py-2.5 text-[13px] text-ink-3">{t('async.none')}</p>
                                ) : null}
                                {footerAction ? (
                                    <div className="mt-1 border-t border-line pt-1">
                                        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => { setOpen(false); footerAction.onClick(); }} className="w-full rounded-lg px-3 py-2 text-start text-[13px] font-medium text-accent hover:bg-hover">
                                            {footerAction.label}
                                        </button>
                                    </div>
                                ) : null}
                            </div>,
                            document.body,
                        ) : null}
                        {open && options.length > 0 ? createPortal(
                            <ul ref={(el) => { panel.current = el; }} style={box} data-select-panel id={listId} role="listbox" aria-label={label} className="no-print glass glass-panel anim-pop fixed z-[90] overflow-auto rounded-[14px] p-1 shadow-[var(--shadow-lg)]">
                                {options.map((o, i) => (
                                    <li
                                        key={o.value}
                                        id={`${fieldId}-opt-${i}`}
                                        role="option"
                                        aria-selected={i === active}
                                        onMouseMove={() => setActive(i)}
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={() => choose(o)}
                                        className={cn('cursor-pointer rounded-lg px-3 py-2 text-sm', i === active ? 'bg-accent-solid text-white' : 'text-ink')}
                                    >
                                        <span className="block truncate">{o.label}</span>
                                        {o.description ? <span className={cn('block truncate text-xs', i === active ? 'text-white' : 'text-ink-3')}>{o.description}</span> : null}
                                    </li>
                                ))}
                                {footerAction ? (
                                    <li role="presentation" className="mt-1 border-t border-line pt-1">
                                        <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => { setOpen(false); footerAction.onClick(); }} className="w-full rounded-lg px-3 py-2 text-start text-[13px] font-medium text-accent hover:bg-hover">
                                            {footerAction.label}
                                        </button>
                                    </li>
                                ) : null}
                            </ul>,
                            document.body,
                        ) : null}
                    </>
                )}
            </div>
        </Field>
    );
}
