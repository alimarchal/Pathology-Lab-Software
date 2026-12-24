import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { StatusBadge } from '@/components/counter/CounterBits';
import { dayTime } from '@/components/dashboard/format';
import type { DashboardStats, LatestOrder } from '@/components/dashboard/types';
import { Badge, Card } from '@/components/ui';
import { relativeTime } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { itemHref } from '@/lib/lab/links';

interface Row {
    id: string;
    href: string;
    title: string;
    sub: ReactNode;
    end: ReactNode;
}

/** At most five rows and a link to the full list. */
function ShortList({ title, href, empty, rows }: { title: string; href: string; empty: string; rows: Row[] }) {
    const { t } = useI18n();
    return (
        <Card className="@container min-w-0 pb-2">
            <div className="flex items-center justify-between gap-4 px-5 pt-5 pb-2">
                <h3 className="text-[15px] font-semibold text-ink">{title}</h3>
                <Link href={href} aria-label={`${t('dash.seeAll')}: ${title}`} className="shrink-0 text-[13px] font-medium text-accent hover:underline">{t('dash.seeAll')}</Link>
            </div>
            {rows.length === 0 ? <p className="px-5 pt-2 pb-8 text-[14px] text-ink-3">{empty}</p> : null}
            <ul>
                {rows.map((r) => (
                    <li key={r.id} className="border-t border-line first:border-t-0">
                        <Link href={r.href} className="flex items-center justify-between gap-3 px-5 py-2.5 transition hover:bg-hover focus-visible:bg-hover">
                            <span className="min-w-0">
                                <span dir="auto" className="block truncate text-[14px] font-medium text-ink rtl:text-right">{r.title}</span>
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
            rows={orders.map((o) => ({ id: o.id, href: `/orders/${o.id}`, title: o.patient, sub: <><span className="hidden @sm:inline"><span className="ltr-iso">{o.order_no}</span> · </span><bdi>{dayTime(o.at)}</bdi></>, end: <StatusBadge group="order" status={o.status} /> }))}
        />
    );
}

const QUEUE = {
    to_enter: { title: 'dash.waitEnter', href: '/worklist' },
    to_verify: { title: 'dash.waitVerify', href: '/approvals/queue' },
    to_approve: { title: 'dash.waitApprove', href: '/approvals/queue' },
} as const;

/** Tests waiting for this person's own step, the most urgent first. */
export function WaitingList({ queue }: { queue: NonNullable<DashboardStats['lists']['queue']> }) {
    const { t } = useI18n();
    return (
        <ShortList
            title={t(QUEUE[queue.stage].title)}
            href={`${QUEUE[queue.stage].href}?filter[stage]=${queue.stage}`}
            empty={t('dash.waitEmpty')}
            rows={queue.rows.map((r) => ({
                id: r.id,
                href: itemHref({ id: r.id, order_id: r.order_id, kind: r.kind === 'lab' ? 'lab' : 'narrative' }),
                title: r.test,
                sub: <><bdi>{r.patient}</bdi> · <span className="ltr-iso">{r.order_no}</span></>,
                end: r.due_at === null ? null : new Date(r.due_at) < new Date() ? <Badge tone="danger">{t('dash.late')}</Badge> : <span className="text-[12.5px] text-ink-3">{t('dash.due', { when: relativeTime(r.due_at) })}</span>,
            }))}
        />
    );
}
