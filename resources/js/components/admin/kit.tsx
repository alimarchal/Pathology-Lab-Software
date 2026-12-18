import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { cn } from '@/lib/cn';
import { Button, Select, Input, Textarea, Switch } from '@/components/ui';
import { MoneyInput } from '@/components/form';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { useLookup } from '@/lib/admin/api';

export interface SubNavItem {
    href: string;
    label: string;
    /** Permission that shows the link (`a|b` = any of). */
    perm?: string;
    /** Path prefix that marks the item active (default: href). */
    match?: string;
}

/** Page-level tabs rendered as links: keeps the URL meaningful, wraps instead of scrolling. */
export function SubNav({ items, label }: { items: ReadonlyArray<SubNavItem>; label: string }) {
    const { url } = usePage();
    const { can } = usePermission();
    const path = url.split('?')[0] ?? '';
    const visible = items.filter((i) => !i.perm || i.perm.split('|').some((x) => can(x)));
    const activeHref = [...visible].sort((a, b) => (b.match ?? b.href).length - (a.match ?? a.href).length).find((i) => path === (i.match ?? i.href) || path.startsWith(`${i.match ?? i.href}/`))?.href;
    return (
        <nav aria-label={label} className="no-print mb-4 flex flex-wrap gap-1 rounded-xl bg-active p-1">
            {visible.map((i) => (
                <Link
                    key={i.href}
                    href={i.href}
                    aria-current={i.href === activeHref ? 'page' : undefined}
                    className={cn('inline-flex h-9 items-center rounded-lg px-3.5 text-sm font-medium transition', i.href === activeHref ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}
                >
                    {i.label}
                </Link>
            ))}
        </nav>
    );
}

/** Action bar that stays at the bottom of the viewport while a long form scrolls (Fitts: Save is always within reach). */
export function StickyBar({ children, note }: { children: ReactNode; note?: ReactNode }) {
    return (
        <div className="no-print sticky bottom-0 z-20 -mx-4 mt-6 flex flex-wrap items-center justify-end gap-3 border-t border-[var(--border)] bg-[color-mix(in_srgb,var(--surface)_88%,transparent)] px-4 py-3 backdrop-blur-xl sm:-mx-6 sm:px-6">
            {note ? <div className="me-auto min-w-0 text-[13px] text-ink-2">{note}</div> : null}
            {children}
        </div>
    );
}

/** Heading + optional hint above a block, used inside editors. */
export function Section({ title, hint, action, children, id }: { title: string; hint?: string; action?: ReactNode; children: ReactNode; id?: string }) {
    return (
        <section id={id} className="min-w-0 rounded-2xl bg-surface p-5 shadow-sm sm:p-6">
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-[16px] font-semibold text-ink">{title}</h2>
                    {hint ? <p className="mt-0.5 max-w-3xl text-[13px] text-ink-3">{hint}</p> : null}
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

/** A labelled on/off row: label + description on the start side, switch on the end side. */
export function ToggleRow({ label, hint, checked, onChange, disabled }: { label: string; hint?: string; checked: boolean; onChange: (v: boolean) => void; disabled?: boolean }) {
    return (
        <div className="flex items-start justify-between gap-4 py-2">
            <div className="min-w-0">
                <p className="text-sm font-medium text-ink">{label}</p>
                {hint ? <p className="text-[13px] text-ink-3">{hint}</p> : null}
            </div>
            <Switch checked={checked} onChange={onChange} label={label} disabled={disabled} />
        </div>
    );
}

export type FieldType = 'text' | 'textarea' | 'number' | 'money' | 'select' | 'switch' | 'date' | 'lookup' | 'email';

export interface FieldSpec {
    key: string;
    label: string;
    type: FieldType;
    required?: boolean;
    hint?: string;
    options?: ReadonlyArray<{ value: string; label: string }>;
    /** lookup endpoint name (/admin/api/lookups/{name}) */
    lookup?: string;
    /** shown only when creating (e.g. branch of a collection centre) */
    createOnly?: boolean;
    upper?: boolean;
    span?: 1 | 2;
    placeholder?: string;
    step?: string;
    /** hide behind "More details" (progressive disclosure for rarely used fields) */
    advanced?: boolean;
}

/** Renders one field of a FieldSpec list bound to a flat values map. */
export function SpecField({ spec, value, onChange, error, disabled }: { spec: FieldSpec; value: unknown; onChange: (v: unknown) => void; error?: string; disabled?: boolean }) {
    const { t } = useI18n();
    const lookup = useLookup(spec.type === 'lookup' ? (spec.lookup ?? null) : null);
    const str = value === null || value === undefined ? '' : String(value);
    const common = { label: spec.label, hint: spec.hint, error, required: spec.required, disabled };
    switch (spec.type) {
        case 'textarea':
            return <Textarea {...common} value={str} onChange={(e) => onChange(e.target.value)} placeholder={spec.placeholder} />;
        case 'select':
            return <Select {...common} value={str} onChange={(e) => onChange(e.target.value)} options={spec.options ?? []} />;
        case 'lookup':
            return (
                <Select
                    {...common}
                    value={str}
                    onChange={(e) => onChange(e.target.value === '' ? null : e.target.value)}
                    options={[{ value: '', label: spec.required ? t('ad.choose') : t('ad.none') }, ...lookup.rows.map((r) => ({ value: r.id, label: r.code ? `${r.name} (${r.code})` : r.name }))]}
                />
            );
        case 'money':
            return <MoneyInput {...common} value={str} onChange={(v) => onChange(v)} />;
        case 'number':
            return <Input {...common} type="number" inputMode="decimal" step={spec.step ?? 'any'} value={str} onChange={(e) => onChange(e.target.value === '' ? '' : e.target.value)} />;
        case 'date':
            return <Input {...common} type="date" value={str.slice(0, 10)} onChange={(e) => onChange(e.target.value === '' ? null : e.target.value)} />;
        case 'switch':
            return <ToggleRow label={spec.label} hint={spec.hint} checked={Boolean(value)} onChange={onChange} disabled={disabled} />;
        case 'email':
            return <Input {...common} type="email" value={str} onChange={(e) => onChange(e.target.value)} />;
        default:
            return <Input {...common} value={str} onChange={(e) => onChange(spec.upper ? e.target.value.toUpperCase() : e.target.value)} placeholder={spec.placeholder} className={spec.upper ? 'uppercase' : undefined} />;
    }
}

/** Debounced value (typing in search boxes, live preview). */
export function useDebounced<T>(value: T, ms = 400): T {
    const [v, setV] = useState(value);
    useEffect(() => {
        const id = setTimeout(() => setV(value), ms);
        return () => clearTimeout(id);
    }, [value, ms]);
    return v;
}

/** Warns before leaving a page with unsaved edits. */
export function useUnsavedGuard(dirty: boolean): void {
    const ref = useRef(dirty);
    ref.current = dirty;
    useEffect(() => {
        const h = (e: BeforeUnloadEvent) => {
            if (ref.current) {
                e.preventDefault();
                e.returnValue = '';
            }
        };
        window.addEventListener('beforeunload', h);
        return () => window.removeEventListener('beforeunload', h);
    }, []);
}

/** "Show more" disclosure for advanced fields. */
export function More({ children, label }: { children: ReactNode; label?: string }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    return (
        <div className="col-span-full">
            <Button variant="ghost" size="sm" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
                {open ? t('ad.fewer') : (label ?? t('ad.more'))}
            </Button>
            {open ? <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">{children}</div> : null}
        </div>
    );
}
