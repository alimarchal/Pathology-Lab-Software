import { useState, type ComponentProps, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Filter, X } from 'lucide-react';
import { Badge, Button } from '@/components/ui';
import { CLAIM_TONE, amount, type Paginated } from '@/lib/insurance';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';

/** Money, always left-to-right and aligned on digits. */
export function Money({ v, strong }: { v: string | number | null | undefined; strong?: boolean }) {
    return <bdi dir="ltr" className={cn('tabular-nums', strong && 'font-semibold')}>{amount(v)}</bdi>;
}

export function Day({ v }: { v: string | null | undefined }) {
    return <bdi dir="ltr">{v ? formatDate(v) : '-'}</bdi>;
}

export function StatusBadge({ status }: { status: string }) {
    const { t } = useI18n();
    return <Badge tone={CLAIM_TONE[status] ?? 'neutral'} dot>{t(`ins.status.${status}` as MessageKey)}</Badge>;
}

export interface Col<T> {
    key: string;
    header: string;
    cell: (row: T) => ReactNode;
    end?: boolean;
    /** Shown as the card title on phones. */
    primary?: boolean;
}

/** A table from md up, stacked cards on phones, so nothing ever scrolls sideways. */
export function Rows<T>({ cols, rows, rowKey, onOpen, label }: { cols: ReadonlyArray<Col<T>>; rows: ReadonlyArray<T>; rowKey: (r: T) => string; onOpen?: (r: T) => void; label: string }) {
    const primary = cols.find((c) => c.primary) ?? cols[0]!;
    const rest = cols.filter((c) => c !== primary);
    const open = (r: T) => (onOpen ? () => onOpen(r) : undefined);
    return (
        <>
            <div className="hidden md:block print:block">
                <table className="print-table w-full table-fixed border-separate border-spacing-0 text-[13px] print:table-auto print:border-collapse" aria-label={label}>
                    <thead>
                        <tr>
                            {cols.map((c) => (
                                <th key={c.key} scope="col" className={cn('border-b border-line px-3 py-2 text-[12px] font-semibold text-ink-3', c.end ? 'text-end' : 'text-start')}>{c.header}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={rowKey(r)} onClick={open(r)} className={cn('hover:bg-hover', onOpen && 'cursor-pointer')}>
                                {cols.map((c) => (
                                    <td key={c.key} className={cn('border-b border-line px-3 py-2.5 align-middle break-words', c.end && 'text-end')}>{c.cell(r)}</td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <ul className="divide-y divide-line md:hidden print:hidden" aria-label={label}>
                {rows.map((r) => (
                    <li key={rowKey(r)} className="py-3" onClick={open(r)}>
                        <div className="mb-1.5 text-[15px] font-semibold text-ink">{primary.cell(r)}</div>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-[13px]">
                            {rest.map((c) => (
                                <div key={c.key} className="contents">
                                    <dt className="text-ink-3">{c.header}</dt>
                                    <dd className="min-w-0 text-end break-words">{c.cell(r)}</dd>
                                </div>
                            ))}
                        </dl>
                    </li>
                ))}
            </ul>
        </>
    );
}

export function Pager({ page, url, query }: { page: Pick<Paginated<unknown>, 'current_page' | 'last_page' | 'total'>; url: string; query: Record<string, unknown> }) {
    const { t } = useI18n();
    if (page.last_page <= 1) return <p className="px-1 pt-3 text-[13px] text-ink-3">{t('ins.total', { n: page.total })}</p>;
    const go = (p: number) => router.get(url, { ...query, page: p }, { preserveState: true, preserveScroll: true });
    return (
        <nav className="flex items-center justify-between gap-3 pt-3" aria-label={t('ins.pages')}>
            <span className="text-[13px] text-ink-3">{t('ins.pageOf', { a: page.current_page, b: page.last_page })}</span>
            <span className="flex gap-2">
                <Button size="sm" disabled={page.current_page <= 1} onClick={() => go(page.current_page - 1)} icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} aria-label={t('ins.prev')} />
                <Button size="sm" disabled={page.current_page >= page.last_page} onClick={() => go(page.current_page + 1)} icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} aria-label={t('ins.next')} />
            </span>
        </nav>
    );
}

/** Filters stay hidden until asked for; the active ones are summarised on the button. */
export function FilterPanel({ url, values, active, children, extra }: { url: string; values: Record<string, string>; active: number; children: (set: (k: string, v: string) => void, v: Record<string, string>) => ReactNode; extra?: ReactNode }) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const [v, setV] = useState(values);
    const set = (k: string, val: string) => setV((x) => ({ ...x, [k]: val }));
    const apply = () => {
        router.get(url, Object.fromEntries(Object.entries(v).filter(([, x]) => x !== '')), { preserveState: true });
        setOpen(false);
    };
    const clear = () => {
        setV({});
        router.get(url, {}, { preserveState: true });
        setOpen(false);
    };
    return (
        <div className="no-print mb-4">
            <div className="flex flex-wrap items-center gap-2">
                <Button size="md" onClick={() => setOpen((o) => !o)} aria-expanded={open} aria-controls="ins-filters" icon={<Filter className="size-4" aria-hidden />} data-testid="filters-toggle">
                    {t('ins.filters')}{active > 0 ? ` (${active})` : ''}
                </Button>
                {active > 0 ? <Button size="md" variant="ghost" onClick={clear} icon={<X className="size-4" aria-hidden />}>{t('ins.clear')}</Button> : null}
                {extra}
            </div>
            {open ? (
                <form id="ins-filters" className="mt-3 grid gap-3 rounded-2xl bg-surface p-4 shadow-sm sm:grid-cols-2 xl:grid-cols-4" onSubmit={(e) => { e.preventDefault(); apply(); }}>
                    {children(set, v)}
                    <div className="flex items-end gap-2 sm:col-span-2 xl:col-span-4">
                        <Button type="submit" variant="primary">{t('ins.apply')}</Button>
                        <Button onClick={() => setOpen(false)}>{t('ins.close')}</Button>
                    </div>
                </form>
            ) : null}
        </div>
    );
}

/** A page-header button that shows only its icon on a phone, so the top bar never overflows. */
export function HeaderAction({ label, icon, ...rest }: { label: string; icon: ReactNode } & Omit<ComponentProps<typeof Button>, 'children' | 'icon' | 'variant'>) {
    return <Button variant="primary" icon={icon} aria-label={label} {...rest}><span className="hidden sm:inline">{label}</span></Button>;
}

export function Stat({ label, value, hint, tone }: { label: string; value: ReactNode; hint?: string; tone?: 'danger' | 'warning' }) {
    return (
        <div className="rounded-2xl bg-surface p-4 shadow-sm">
            <p className="text-[12px] text-ink-3">{label}</p>
            <p className={cn('mt-1 text-xl font-semibold tabular-nums', tone === 'danger' && 'text-danger', tone === 'warning' && 'text-warning')}>{value}</p>
            {hint ? <p className="mt-0.5 text-[12px] text-ink-3">{hint}</p> : null}
        </div>
    );
}

export function Section({ title, action, children }: { title: string; action?: ReactNode; children: ReactNode }) {
    return (
        <section className="mb-6 rounded-2xl bg-surface p-4 shadow-sm sm:p-5 print:mb-4 print:break-inside-avoid print:rounded-none print:p-0 print:shadow-none">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-[17px] font-semibold text-ink">{title}</h2>
                {action}
            </div>
            {children}
        </section>
    );
}
