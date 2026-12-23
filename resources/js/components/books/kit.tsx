import { useId, useState, type ReactNode } from 'react';
import { AlertCircle, ListFilter, RefreshCw, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { LinkTabs } from '@/components/finance/bits';
import { Badge, Button, Skeleton, Stat as UiStat, type Tone } from '@/components/ui';
import { fmt, fmtAcc, type Period } from '@/lib/accounting';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { HttpError } from '@/lib/http';

export interface Crumb {
    label: string;
    href?: string;
}

/**
 * Standard accounting page: shell, breadcrumb (Money / Books / ...) and the Books sections. The menu has ONE Books entry, so every section
 * is reached from this row; a `detail` page (one voucher, one report) leaves it out and goes back by the breadcrumb.
 */
export function BooksPage({ title, subtitle, crumbs = [], actions, children, narrow, detail }: { title: string; subtitle?: ReactNode; crumbs?: Crumb[]; actions?: ReactNode; children: ReactNode; narrow?: boolean; detail?: boolean }) {
    const { t } = useI18n();
    return (
        <AppLayout title={title} subtitle={subtitle} actions={actions} narrow={narrow} crumbs={crumbs.length ? [{ label: t('nav.group.money') }, { label: t('nav.i.books'), href: '/books' }, ...crumbs] : undefined}>
            {detail ? null : (
                <LinkTabs
                    label={t('books.tabs.label')}
                    items={[
                        { href: '/books', label: t('acc.nav.overview'), perm: 'accounting.view' },
                        { href: '/books/journal', label: t('acc.nav.journal'), perm: 'accounting.view' },
                        { href: '/books/ledger', label: t('acc.nav.ledger'), perm: 'accounting.reports' },
                        { href: '/books/reports', label: t('acc.nav.reports'), perm: 'accounting.reports' },
                        { href: '/books/accounts', label: t('acc.nav.accounts'), perm: 'accounting.view' },
                        { href: '/books/periods', label: t('acc.nav.periods'), perm: 'accounting.view' },
                        { href: '/books/banks', label: t('acc.banks.accounts'), perm: 'accounting.view' },
                        { href: '/books/banks/payments', label: t('acc.pay.title'), perm: 'accounting.view' },
                    ]}
                />
            )}
            {children}
        </AppLayout>
    );
}

/** An amount in a table cell: LTR-isolated (safe inside RTL), tabular, negatives in red brackets or with a minus. */
export function Amount({ value, brackets = false, dash = false, className, strong }: { value: string | number | null | undefined; brackets?: boolean; dash?: boolean; className?: string; strong?: boolean }) {
    if (value === null || value === undefined || value === '') return null;
    const n = Number(value);
    const text = brackets || dash ? fmtAcc(value, dash) : fmt(value);
    return (
        <bdi dir="ltr" className={cn('tabular-nums', n < -0.004 && 'text-danger', strong && 'font-semibold', className)}>
            {text}
        </bdi>
    );
}

export function StatusPill({ status }: { status: string }) {
    const { t } = useI18n();
    const tone: Record<string, Tone> = { draft: 'warning', posted: 'success', open: 'success', closed: 'warning', locked: 'neutral', void: 'danger', reversed: 'danger' };
    return <Badge tone={tone[status] ?? 'neutral'} dot>{t(`acc.status.${status}` as MessageKey)}</Badge>;
}

export function PeriodPill({ status }: { status: Period['status'] }) {
    return <StatusPill status={status} />;
}

export function ErrorBox({ error, onRetry }: { error: HttpError | Error | string | null; onRetry?: () => void }) {
    const { t } = useI18n();
    if (!error) return null;
    const msg = typeof error === 'string' ? error : error.message;
    return (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-2xl bg-danger-soft px-5 py-4 text-[14px] text-danger">
            <AlertCircle className="size-5 shrink-0" aria-hidden />
            <span className="min-w-0 flex-1">{msg || t('common.loadError')}</span>
            {onRetry ? (
                <Button size="sm" icon={<RefreshCw className="size-3.5" aria-hidden />} onClick={onRetry}>{t('common.retry')}</Button>
            ) : null}
        </div>
    );
}

export function SkeletonBlock({ rows = 6 }: { rows?: number }) {
    const { t } = useI18n();
    return (
        <div role="status" aria-label={t('common.loading')} className="flex flex-col gap-2 p-5">
            {Array.from({ length: rows }, (_, i) => <Skeleton key={i} className="h-8 w-full" />)}
        </div>
    );
}

/** `note` spelling of the shared `Stat`, still used outside the books. */
export function Stat({ label, value, note }: { label: string; value: ReactNode; note?: ReactNode }) {
    return <UiStat label={label} value={value} hint={note} />;
}

export interface ActiveChip {
    key: string;
    label: string;
    value: string;
}

/**
 * Filter strip of the financial reports: a "Filters" button with a count badge that opens the panel (hidden by default), the quick choice
 * beside it, the active filters as removable chips and a one-line caption that is always visible.
 */
export function FilterPanel({ chips, onRemove, onClear, children, caption, quick, actions }: {
    chips: ActiveChip[];
    onRemove: (key: string) => void;
    onClear: () => void;
    children: ReactNode;
    caption?: ReactNode;
    /** always-visible choice people switch all day (period) */
    quick?: ReactNode;
    actions?: ReactNode;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(false);
    const id = useId();
    return (
        <div className="no-print mb-4 flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-2">
                {quick}
                <Button
                    icon={<ListFilter className="size-4" aria-hidden />}
                    aria-expanded={open}
                    aria-controls={id}
                    onClick={() => setOpen((o) => !o)}
                    data-testid="filters-toggle"
                >
                    {t('acc.filters')}
                    {chips.length ? <span className="ms-1 grid min-w-5 place-items-center rounded-full bg-accent-solid px-1.5 text-[11px] font-semibold text-white" data-testid="filters-count">{chips.length}</span> : null}
                </Button>
                <div className="ms-auto flex flex-wrap items-center gap-2">{actions}</div>
            </div>
            {open ? (
                <div id={id} role="group" aria-label={t('acc.filters')} className="grid grid-cols-1 gap-4 rounded-2xl bg-surface p-4 shadow-sm sm:grid-cols-2 sm:p-5 lg:grid-cols-4">{children}</div>
            ) : <div id={id} hidden />}
            {chips.length ? (
                <div className="flex flex-wrap items-center gap-2">
                    {chips.map((c) => (
                        <span key={c.key} className="inline-flex max-w-full items-center gap-1 rounded-full bg-accent-soft py-1 ps-3 pe-1 text-[12px] font-medium text-accent">
                            <span className="truncate">{c.label}: <bdi>{c.value}</bdi></span>
                            <button type="button" onClick={() => onRemove(c.key)} aria-label={t('acc.filter.remove', { name: c.label })} className="grid size-5 shrink-0 place-items-center rounded-full hover:bg-active">
                                <X className="size-3" aria-hidden />
                            </button>
                        </span>
                    ))}
                    {chips.length > 1 ? <Button size="sm" variant="ghost" onClick={onClear}>{t('acc.clearAll')}</Button> : null}
                </div>
            ) : null}
            {caption ? <p className="text-[13px] text-ink-3" data-testid="scope-caption">{caption}</p> : null}
        </div>
    );
}
