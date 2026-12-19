import { useState, type ReactNode } from 'react';
import { PrintPreviewSheet } from '@/components/print/PrintPreviewSheet';
import { Link, usePage } from '@inertiajs/react';
import { FileText, Receipt, Tags } from 'lucide-react';
import { Badge, type Tone } from '@/components/ui';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { statusLabel, toneFor } from '@/lib/counter';
import { cn } from '@/lib/cn';

export function StatusBadge({ group, status }: { group: 'order' | 'invoice' | 'approval' | 'sample'; status: string }) {
    return (
        <Badge tone={toneFor(group, status)} dot>
            {statusLabel(status)}
        </Badge>
    );
}

export function FlagBadges({ vip, infectious, pregnant }: { vip?: boolean; infectious?: boolean; pregnant?: boolean }) {
    const { t } = useI18n();
    const items: Array<[boolean | undefined, string, Tone]> = [[vip, t('cn.flag.vip'), 'accent'], [infectious, t('cn.flag.infectious'), 'danger'], [pregnant, t('cn.flag.pregnant'), 'warning']];
    return (
        <>
            {items.filter(([on]) => on).map(([, label, tone]) => (
                <Badge key={label} tone={tone}>
                    {label}
                </Badge>
            ))}
        </>
    );
}

/** `<a>` that looks like a Button: print PDFs open in a new tab (the browser PDF viewer prints them). */
export function DocLink({ href, icon, children, variant = 'secondary', size = 'md', testId, preview }: { preview?: 'invoice' | 'receipt'; testId?: string; href: string; icon: ReactNode; children: ReactNode; variant?: 'primary' | 'secondary'; size?: 'sm' | 'md' | 'lg' }) {
    const sizes = { sm: 'h-8 px-3 text-[13px] gap-1.5', md: 'h-9 px-4 text-sm gap-2', lg: 'h-11 px-5 text-[15px] gap-2' } as const;
    const [open, setOpen] = useState(false);
    return (
        <>
        <a
            href={href}
            data-testid={testId}
            target="_blank"
            rel="noopener noreferrer"
            onClick={preview ? (e) => { if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return; e.preventDefault(); setOpen(true); } : undefined}
            className={cn(
                'no-print inline-flex shrink-0 items-center justify-center rounded-[10px] font-medium transition active:scale-[0.98]',
                variant === 'primary' ? 'bg-accent-solid text-white shadow-sm hover:brightness-110' : 'bg-surface text-ink shadow-sm hover:bg-hover',
                sizes[size],
            )}
        >
            {icon}
            {children}
        </a>
        {preview ? <PrintPreviewSheet open={open} onClose={() => setOpen(false)} url={href} kind={preview} /> : null}
        </>
    );
}

/** Receipt (80 mm), invoice (A4) and sample labels for one order: the three prints the counter needs. */
export function PrintDocs({ invoiceId, orderId, size = 'md', samples = true, primaryReceipt = false, testIds = false }: { invoiceId?: string | null; orderId?: string | null; size?: 'sm' | 'md' | 'lg'; samples?: boolean; primaryReceipt?: boolean; testIds?: boolean }) {
    const { t } = useI18n();
    const { can } = usePermission();
    return (
        <div className="flex flex-wrap gap-2" data-testid="print-docs">
            {invoiceId && can('invoices.print') ? (
                <>
                    <DocLink size={size} variant={primaryReceipt ? 'primary' : 'secondary'} testId={testIds ? 'print-receipt' : undefined} preview="receipt" href={`/print/receipt?invoice_id=${invoiceId}`} icon={<Receipt className="size-4" aria-hidden />}>
                        {t('cn.print.receipt')}
                    </DocLink>
                    <DocLink size={size} testId={testIds ? 'print-invoice' : undefined} preview="invoice" href={`/print/invoices/${invoiceId}`} icon={<FileText className="size-4" aria-hidden />}>
                        {t('cn.print.invoice')}
                    </DocLink>
                </>
            ) : null}
            {orderId && samples && can('samples.print_label') ? (
                <DocLink size={size} href={`/print/labels?order_id=${orderId}`} icon={<Tags className="size-4" aria-hidden />}>
                    {t('cn.print.labels')}
                </DocLink>
            ) : null}
        </div>
    );
}

export function SectionTitle({ children, action }: { children: ReactNode; action?: ReactNode }) {
    return (
        <div className="mb-3 flex items-center justify-between gap-3">
            <h2 className="text-[15px] font-semibold text-ink">{children}</h2>
            {action}
        </div>
    );
}

export function KeyValue({ label, children, className }: { label: string; children: ReactNode; className?: string }) {
    return (
        <div className={cn('flex min-w-0 flex-col gap-0.5', className)}>
            <dt className="text-[13px] text-ink-2">{label}</dt>
            <dd className="min-w-0 text-sm break-words text-ink">{children || <span className="text-ink-3">-</span>}</dd>
        </div>
    );
}

const BILLING_TABS = [
    { key: '/billing', perm: 'invoices.view', label: 'cn.tab.invoices' },
    { key: '/billing/approvals', perm: 'invoices.view', label: 'cn.tab.approvals' },
    { key: '/billing/shifts', perm: 'shifts.open', label: 'cn.tab.shifts' },
    { key: '/billing/day-close', perm: 'shifts.view_all', label: 'cn.tab.dayClose' },
    { key: '/billing/commissions', perm: 'commissions.view', label: 'cn.tab.commissions' },
    { key: '/billing/payouts', perm: 'commissions.view', label: 'cn.tab.payouts' },
    { key: '/billing/coupons', perm: 'coupons.view', label: 'cn.tab.coupons' },
    { key: '/billing/discounts', perm: 'invoices.view', label: 'cn.tab.discounts' },
] as const;

/** Section switcher shown on every billing screen. Only the screens the user may open appear. */
export function BillingTabs() {
    const { t } = useI18n();
    const { can } = usePermission();
    const { url } = usePage();
    const path = url.split('?')[0] ?? url;
    const tabs = BILLING_TABS.filter((b) => can(b.perm));
    return (
        <nav aria-label={t('cn.tab.aria')} className="no-print -mx-1 mb-4 overflow-x-auto px-1 pb-1">
            <ul className="flex min-w-max gap-1">
                {tabs.map((b) => {
                    const active = b.key === '/billing' ? path === '/billing' || path.startsWith('/billing/invoices') : path === b.key;
                    return (
                        <li key={b.key}>
                            <Link
                                href={b.key}
                                aria-current={active ? 'page' : undefined}
                                className={cn('inline-flex h-9 items-center rounded-[10px] px-3 text-[13px] font-medium transition', active ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink')}
                            >
                                {t(b.label)}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
