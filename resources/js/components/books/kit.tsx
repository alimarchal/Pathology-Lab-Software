import { useId, useState, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { AlertCircle, ListFilter, RefreshCw, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { SubNav } from '@/components/admin/kit';
import { Badge, Button, Card, Skeleton, type Tone } from '@/components/ui';
import { fmt, fmtAcc, type Period } from '@/lib/accounting';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { HttpError } from '@/lib/http';
import type { SharedProps } from '@/types/shared';

export interface Crumb {
    label: string;
    href?: string;
}

/** Standard accounting page: shell, section tabs, breadcrumb (Accounting / ...), page heading row with primary action. */
export function BooksPage({ title, subtitle, crumbs = [], actions, children, narrow }: { title: string; subtitle?: string; crumbs?: Crumb[]; actions?: ReactNode; children: ReactNode; narrow?: boolean }) {
    const { t } = useI18n();
    const simple = (usePage<SharedProps>().props.auth?.permissions ?? []).some((p) => p.startsWith('finance.'));
    return (
        <AppLayout title={title} wide={!narrow} crumbs={crumbs.length ? [{ label: t('acc.crumb.root'), href: '/books' }, ...crumbs] : undefined}>
            <SubNav
                label={t('books.tabs.label')}
                items={[
                    { href: '/books', label: t('acc.nav.overview'), perm: 'accounting.view' },
                    { href: '/books/journal', label: t('acc.nav.journal'), perm: 'accounting.view' },
                    { href: '/books/ledger', label: t('acc.nav.ledger'), perm: 'accounting.reports' },
                    { href: '/books/reports', label: t('acc.nav.reports'), perm: 'accounting.reports' },
                    { href: '/books/accounts', label: t('acc.nav.accounts'), perm: 'accounting.view' },
                    { href: '/books/periods', label: t('acc.nav.periods'), perm: 'accounting.view' },
                    { href: '/books/banks', label: t('acc.nav.banks'), perm: 'accounting.view' },
                ]}
            />
            {simple ? <p className="no-print mb-3 text-[13px] text-ink-3"><Link href="/finance/money" className="rounded text-accent hover:underline">{t('fin.books.link')}</Link></p> : null}
            {subtitle || actions ? (
                <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
                    <p className="no-print max-w-3xl text-[15px] text-ink-2">{subtitle}</p>
                    <div className="no-print flex flex-wrap items-center gap-2">{actions}</div>
                </div>
            ) : null}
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

/** KPI tile: label, one big figure, one line of context. */
export function Stat({ label, value, note, tone, href, testId }: { label: string; value: ReactNode; note?: ReactNode; tone?: 'danger' | 'success'; href?: string; testId?: string }) {
    const body = (
        <Card className={cn('flex h-full flex-col gap-1 p-5 transition', href && 'hover:shadow-md')}>
            <p className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{label}</p>
            <p data-testid={testId} className={cn('text-[26px] leading-9 font-semibold tracking-tight text-ink', tone === 'danger' && 'text-danger', tone === 'success' && 'text-success')}>{value !== '…' ? <bdi dir="ltr" className="me-1.5 text-[13px] font-medium text-ink-3">PKR</bdi> : null}{value}</p>
            {note ? <p className="text-[13px] text-ink-3">{note}</p> : null}
        </Card>
    );
    return href ? <Link href={href} className="block rounded-2xl">{body}</Link> : body;
}

export interface ActiveChip {
    key: string;
    label: string;
    value: string;
}

/**
 * Filter strip used by every report and list that is not a DataList: a "Filters" button with a count badge that opens the panel
 * (hidden by default, addendum 16), plus the active filters as removable chips and a one-line caption that is always visible and printed.
 */
export function FilterPanel({ chips, onRemove, onClear, children, caption, defaultOpen = false, actions }: {
    chips: ActiveChip[];
    onRemove: (key: string) => void;
    onClear: () => void;
    children: ReactNode;
    caption?: ReactNode;
    defaultOpen?: boolean;
    actions?: ReactNode;
}) {
    const { t } = useI18n();
    const [open, setOpen] = useState(defaultOpen);
    const id = useId();
    return (
        <div className="no-print mb-4 flex flex-col gap-3">
            <div className="flex flex-wrap items-center gap-2">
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
                {chips.map((c) => (
                    <span key={c.key} className="inline-flex h-8 items-center gap-1 rounded-full bg-accent-soft ps-3 pe-1 text-[13px] text-accent">
                        <span className="text-ink-2">{c.label}:</span> <bdi>{c.value}</bdi>
                        <button type="button" onClick={() => onRemove(c.key)} aria-label={t('acc.filter.remove', { name: c.label })} className="grid size-6 place-items-center rounded-full hover:bg-active">
                            <X className="size-3.5" aria-hidden />
                        </button>
                    </span>
                ))}
                {chips.length > 1 ? <Button size="sm" variant="ghost" onClick={onClear}>{t('acc.clearAll')}</Button> : null}
                <div className="ms-auto flex flex-wrap items-center gap-2">{actions}</div>
            </div>
            {open ? (
                <Card className="p-5" >
                    <div id={id} role="group" aria-label={t('acc.filters')} className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">{children}</div>
                </Card>
            ) : <div id={id} hidden />}
            {caption ? <p className="text-[13px] text-ink-3" data-testid="scope-caption">{caption}</p> : null}
        </div>
    );
}

/** Second-level tabs of "Banks and payments". */
export function BanksTabs() {
    const { t } = useI18n();
    return (
        <SubNav
            label={t('acc.banks.tabs')}
            items={[
                { href: '/books/banks', label: t('acc.banks.accounts'), perm: 'accounting.view', match: '/books/banks' },
                { href: '/books/banks/payments', label: t('acc.pay.title'), perm: 'accounting.view' },
            ]}
        />
    );
}
