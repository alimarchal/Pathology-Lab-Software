import { useEffect, useRef, useState, type InputHTMLAttributes, type ReactNode } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { cn } from '@/lib/cn';
import { Button, Select, Input, MenuItem, Popover, SettingRow, Textarea, Switch, controlClass, SelectBox } from '@/components/ui';
import { MoneyInput } from '@/components/form';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { useLookup } from '@/lib/admin/api';

export interface SubNavItem {
    href: string;
    label: string;
    /** Permission that shows the link (`a|b` = any of). */
    perm?: string;
    /** Path prefix that marks the item active as well as `href` itself. */
    match?: string;
    /** Rarely used: goes into the "More" menu at the end of the row. */
    more?: boolean;
}

const pill = (on: boolean): string => cn('inline-flex h-8 shrink-0 items-center gap-1 rounded-lg px-3 text-[13px] font-medium whitespace-nowrap transition', on ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink');

/** Page-level tabs rendered as links: every tab has its own address. Rare ones sit in a "More" menu. */
export function SubNav({ items, label }: { items: ReadonlyArray<SubNavItem>; label: string }) {
    const { url } = usePage();
    const { t } = useI18n();
    const { can } = usePermission();
    const path = url.split('?')[0] ?? '';
    const visible = items.filter((i) => !i.perm || i.perm.split('|').some((x) => can(x)));
    // an item whose address has a query (`/inventory?view=items`) wins only when the current address carries that query
    const score = (i: SubNavItem): number => {
        const [p, q] = i.href.split('?');
        if (q) return path === p && (url.split('?')[1] ?? '').split('&').includes(q) ? 1000 : 0;
        return Math.max(...[p ?? '', i.match ?? ''].map((h) => (h && (path === h || path.startsWith(`${h}/`)) ? h.length : 0)));
    };
    const best = visible.map((i) => ({ i, n: score(i) })).sort((a, b) => b.n - a.n)[0];
    const activeHref = best && best.n > 0 ? best.i.href : undefined;
    const row = visible.filter((i) => !i.more);
    const more = visible.filter((i) => i.more);
    const activeMore = more.find((i) => i.href === activeHref);
    if (visible.length < 2) return null;
    return (
        <nav aria-label={label} className="no-print mb-4 flex w-fit max-w-full items-center gap-0.5 rounded-[10px] bg-active p-0.5">
            <div className="flex min-w-0 gap-0.5 overflow-x-auto">
                {row.map((i) => (
                    <Link key={i.href} href={i.href} aria-current={i.href === activeHref ? 'page' : undefined} className={pill(i.href === activeHref)}>
                        {i.label}
                    </Link>
                ))}
            </div>
            {more.length > 0 ? (
                <Popover
                    role="menu" align="end" label={t('rng.navMore')} panelClassName="w-56" className="shrink-0"
                    trigger={(p) => <button type="button" {...p} className={pill(activeMore !== undefined)} data-testid="subnav-more">{activeMore?.label ?? t('rng.navMore')}<ChevronDown className="size-3.5" aria-hidden /></button>}
                >
                    {more.map((i) => <MenuItem key={i.href} aria-current={i.href === activeHref ? 'page' : undefined} onClick={() => router.visit(i.href)}>{i.label}</MenuItem>)}
                </Popover>
            ) : null}
        </nav>
    );
}

/** Save bar that floats at the bottom of the viewport while a long form scrolls (above the tab bar on phones). */
export function StickyBar({ children, note }: { children: ReactNode; note?: ReactNode }) {
    return (
        <div className="no-print sticky bottom-20 z-20 mt-5 flex flex-wrap items-center justify-end gap-2 rounded-2xl bg-[color-mix(in_srgb,var(--surface)_92%,transparent)] px-4 py-3 shadow-[var(--shadow-md)] ring-1 ring-line backdrop-blur-xl sm:px-5 md:bottom-4">
            {note ? <div className="me-auto min-w-0 text-[13px] text-ink-2">{note}</div> : null}
            {children}
        </div>
    );
}

/** Heading above one plain card: the free-form sibling of SettingsGroup (use that one for label/control rows). */
export function Section({ title, hint, action, children, id }: { title: string; hint?: string; action?: ReactNode; children: ReactNode; id?: string }) {
    return (
        <section id={id} className="flex min-w-0 scroll-mt-20 flex-col gap-2">
            <div className="flex flex-wrap items-end justify-between gap-x-3 gap-y-2 px-1">
                <div className="min-w-0">
                    <h2 className="text-[15px] font-semibold text-ink">{title}</h2>
                    {hint ? <p className="mt-0.5 max-w-3xl text-[13px] text-ink-3">{hint}</p> : null}
                </div>
                {action}
            </div>
            <div className="min-w-0 rounded-2xl bg-surface p-4 shadow-sm sm:p-5">{children}</div>
        </section>
    );
}

interface RowProps {
    label: string;
    help?: string;
    error?: string;
    disabled?: boolean;
}

/** SettingRow with a text / number / date box. */
export function RowInput({ label, help, error, disabled, value, onChange, stacked, className, ...rest }: RowProps & { value: string | number; onChange: (v: string) => void; stacked?: boolean } & Omit<InputHTMLAttributes<HTMLInputElement>, 'onChange' | 'value'>) {
    return (
        <SettingRow label={label} help={help} error={error} stacked={stacked}>
            <input aria-label={label} aria-invalid={error ? true : undefined} disabled={disabled} value={value} onChange={(e) => onChange(e.target.value)} className={cn(controlClass, className)} {...rest} />
        </SettingRow>
    );
}

/** SettingRow with a dropdown. */
export function RowSelect({ label, help, error, disabled, value, onChange, options, ...rest }: RowProps & { value: string; onChange: (v: string) => void; options: ReadonlyArray<{ value: string; label: string }>; 'data-testid'?: string }) {
    return (
        <SettingRow label={label} help={help} error={error}>
            <div className="relative">
                <SelectBox aria-label={label} aria-invalid={error ? true : undefined} disabled={disabled} value={value} onChange={(e) => onChange(e.target.value)} className={cn(controlClass, 'appearance-none pe-9')} {...rest}>
                    {options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </SelectBox>
                <ChevronDown className="pointer-events-none absolute end-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
            </div>
        </SettingRow>
    );
}

/** SettingRow with a multi-line box below the label. */
export function RowTextarea({ label, help, error, disabled, value, onChange, rows = 2 }: RowProps & { value: string; onChange: (v: string) => void; rows?: number }) {
    return (
        <SettingRow label={label} help={help} error={error} stacked>
            <textarea aria-label={label} aria-invalid={error ? true : undefined} rows={rows} disabled={disabled} value={value} onChange={(e) => onChange(e.target.value)} className={cn(controlClass, 'h-auto py-2 leading-snug')} />
        </SettingRow>
    );
}

/** SettingRow with an on/off switch. */
export function RowSwitch({ label, help, error, disabled, checked, onChange }: RowProps & { checked: boolean; onChange: (v: boolean) => void }) {
    return (
        <SettingRow label={label} help={help} error={error} inline>
            <Switch checked={checked} onChange={onChange} label={label} disabled={disabled} />
        </SettingRow>
    );
}

/** Native disclosure inside a SettingsGroup or Section: rare options stay one click away. */
export function Disclosure({ label, children, className }: { label: string; children: ReactNode; className?: string }) {
    return (
        <details className={cn('group', className)}>
            <summary className="flex cursor-pointer list-none items-center gap-1.5 text-[13px] font-medium text-accent [&::-webkit-details-marker]:hidden">
                <ChevronDown className="size-4 -rotate-90 transition group-open:rotate-0 rtl:rotate-90 rtl:group-open:rotate-0" aria-hidden />
                {label}
            </summary>
            {children}
        </details>
    );
}

/** One choice of a page's tabs kept in the address (`?tab=x`), so links and reloads open the same tab. */
export function useUrlTab<K extends string>(keys: ReadonlyArray<K>, fallback: K): [K, (k: K) => void] {
    const read = (): K => {
        const v = new URLSearchParams(window.location.search).get('tab');
        return keys.find((k) => k === v) ?? fallback;
    };
    const [tab, setTab] = useState<K>(read);
    const change = (k: K) => {
        setTab(k);
        const u = new URL(window.location.href);
        u.searchParams.set('tab', k);
        // through Inertia so its own history entry knows the new address
        router.replace({ url: `${u.pathname}${u.search}`, preserveState: true, preserveScroll: true });
    };
    return [keys.includes(tab) ? tab : fallback, change];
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
