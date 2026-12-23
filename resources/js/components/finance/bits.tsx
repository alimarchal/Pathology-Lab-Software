import { useEffect, useRef, type HTMLAttributes, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { Card } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

export interface LinkTab {
    href: string;
    label: string;
    /** `a|b` = any of. */
    perm?: string;
}

/** The `Tabs` look for sibling SCREENS (links, so they open in a new tab and keep history). Only what the user may open; a single one is not shown. */
export function LinkTabs({ items, label }: { items: ReadonlyArray<LinkTab>; label: string }) {
    const { url } = usePage();
    const { can } = usePermission();
    const active = useRef<HTMLAnchorElement>(null);
    const path = url.split('?')[0] ?? '';
    const visible = items.filter((i) => !i.perm || i.perm.split('|').some((p) => can(p)));
    const current = [...visible].sort((a, b) => b.href.length - a.href.length).find((i) => path === i.href || path.startsWith(`${i.href}/`))?.href;
    // on a phone the row scrolls: bring the current screen into view
    useEffect(() => { active.current?.scrollIntoView({ inline: 'nearest', block: 'nearest' }); }, [current]);
    if (visible.length < 2) return null;
    return (
        <nav aria-label={label} className="no-print mb-4 flex">
            <div className="inline-flex max-w-full gap-0.5 overflow-x-auto rounded-[10px] bg-active p-0.5">
                {visible.map((i) => (
                    <Link
                        key={i.href}
                        ref={i.href === current ? active : undefined}
                        href={i.href}
                        aria-current={i.href === current ? 'page' : undefined}
                        className={cn('inline-flex h-7 shrink-0 items-center rounded-lg px-3 text-[13px] font-medium whitespace-nowrap transition', i.href === current ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}
                    >
                        {i.label}
                    </Link>
                ))}
            </div>
        </nav>
    );
}

type Area = 'billing' | 'shifts' | 'commissions' | 'coupons';
const DISCOUNTS = { href: '/billing/discounts', label: 'cn.tab.discounts', perm: 'invoices.view' } as const;
const AREAS: Record<Area, ReadonlyArray<{ href: string; label: MessageKey; perm: string }>> = {
    billing: [{ href: '/billing', label: 'cn.tab.invoices', perm: 'invoices.view' }, { href: '/billing/approvals', label: 'cn.tab.approvals', perm: 'invoices.view' }],
    shifts: [{ href: '/billing/shifts', label: 'cn.tab.shifts', perm: 'shifts.open' }, { href: '/billing/day-close', label: 'cn.tab.dayClose', perm: 'shifts.view_all' }],
    commissions: [{ href: '/billing/commissions', label: 'cn.tab.commissions', perm: 'commissions.view' }, { href: '/billing/payouts', label: 'cn.tab.payouts', perm: 'commissions.view' }],
    coupons: [{ href: '/billing/coupons', label: 'cn.tab.coupons', perm: 'coupons.view' }, DISCOUNTS],
};

/** The two screens behind one Money menu entry. Without the coupons entry in the menu, Discounts is reached from Billing. */
export function MoneyTabs({ area }: { area: Area }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const noCoupons = !can('coupons.view');
    const items = area === 'billing' && noCoupons ? [...AREAS.billing, DISCOUNTS] : area === 'coupons' && noCoupons ? [...AREAS.billing, DISCOUNTS] : AREAS[area];
    return <LinkTabs label={t('cn.tab.aria')} items={items.map((i) => ({ ...i, label: t(i.label) }))} />;
}

/** One plain section: heading row and a flush body (table or divided list). */
export function Panel({ title, action, children, className, ...rest }: Omit<HTMLAttributes<HTMLDivElement>, 'title'> & { title: ReactNode; action?: ReactNode }) {
    return (
        <Card className={cn('min-w-0 pb-2', className)} {...rest}>
            <div className="flex items-center justify-between gap-3 px-4 pt-4 pb-1.5 sm:px-6">
                <h2 className="text-[15px] font-semibold text-ink">{title}</h2>
                {action}
            </div>
            {children}
        </Card>
    );
}

/** Label over value, in one wrapping row. */
export function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-[12.5px] text-ink-3">{label}</dt>
            <dd className="mt-0.5 text-[14px] text-ink">{children}</dd>
        </div>
    );
}

/** Header cell of the hand-made tables, same look as the DataList header. */
export const TH = 'border-b border-line py-2.5 text-xs font-medium tracking-wide whitespace-nowrap text-ink-3';
