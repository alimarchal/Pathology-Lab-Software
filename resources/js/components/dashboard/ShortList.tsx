import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { StatusBadge } from '@/components/counter/CounterBits';
import type { DashboardStats, LatestOrder } from '@/components/dashboard/types';
import { Badge, Card } from '@/components/ui';
import { formatDate, relativeTime } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { itemHref } from '@/lib/lab/links';

interface Row {
    id: string;
    href: string;
    title: string;
    sub: ReactNode;
    end: ReactNode;
}

/** At most six rows and a link to the full list. */
function ShortList({ title, href, empty, rows }: { title: string; href: string; empty: string; rows: Row[] }) {
    const { t } = useI18n();
    return (
        <Card className="min-w-0 pb-2">
            <div className="flex items-center justify-between gap-4 px-5 pt-5 pb-2">
                <h3 className="text-[15px] font-semibold text-ink">{title}</h3>
                <Link href={href} aria-label={`${t('dash.seeAll')}: ${title}`} className="shrink-0 text-[13px] font-medium text-accent hover:underline">{t('dash.seeAll')}</Link>
            </div>
            {rows.length === 0 ? <p className="px-5 pt-2 pb-8 text-[14px] text-ink-3">{empty}</p> : null}
            <ul>
                {rows.map((r) => (
                    <li key={r.id} className="border-t border-[var(--border)] first:border-t-0">
                        <Link href={r.href} className="flex items-center justify-between gap-3 px-5 py-2.5 transition hover:bg-hover focus-visible:bg-hover">
                            <span className="min-w-0">
                                <span className="block truncate text-[14px] font-medium text-ink">{r.title}</span>
                                <span className="block truncate text-[12.5px] text-ink-3">{r.sub}</span>
                            </span>
                            <span className="shrink-0 text-end">{r.end}</span>
                        </Link>
                    </li>
                ))}
            </ul>
        </Card>
    );
}

export function LatestOrders({ orders }: { orders: LatestOrder[] }) {
    const { t } = useI18n();
    return (
        <ShortList
            title={t('dash.latest')}
            href="/orders"
            empty={t('dash.latestEmpty')}
            rows={orders.map((o) => ({ id: o.id, href: `/orders/${o.id}`, title: o.patient, sub: <><span className="ltr-iso">{o.order_no}</span> · <bdi>{formatDate(o.at, true)}</bdi></>, end: <StatusBadge group="order" status={o.status} /> }))}
        />
    );
}

export function WaitingList({ approvals }: { approvals: NonNullable<DashboardStats['lists']['approvals']> }) {
    const { t } = useI18n();
    const approve = approvals.stage === 'to_approve';
    return (
        <ShortList
            title={t(approve ? 'dash.waitApprove' : 'dash.waitVerify')}
            href={`/approvals/queue?filter[stage]=${approvals.stage}`}
            empty={t('dash.waitEmpty')}
            rows={approvals.rows.map((r) => ({
                id: r.id,
                href: itemHref({ id: r.id, order_id: r.order_id, kind: r.kind === 'lab' ? 'lab' : 'narrative' }),
                title: r.test,
                sub: <><bdi>{r.patient}</bdi> · <span className="ltr-iso">{r.order_no}</span></>,
                end: r.due_at === null ? null : new Date(r.due_at) < new Date() ? <Badge tone="danger">{t('dash.late')}</Badge> : <span className="text-[12.5px] text-ink-3">{t('dash.due', { when: relativeTime(r.due_at) })}</span>,
            }))}
        />
    );
}
