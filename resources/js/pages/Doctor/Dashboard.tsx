import { useState } from 'react';
import { router } from '@inertiajs/react';
import { FileCheck2 } from 'lucide-react';
import { Button, Card, EmptyState, LinkButton, Stat } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { OrderRow } from '@/components/doctor/OrderRow';
import type { DoctorOrder, DoctorProfile, StageCounts } from '@/components/doctor/types';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Props {
    referrer: DoctorProfile;
    counts: StageCounts;
    notifications: { unread: number; items: Array<{ id: string; kind: 'report_ready' | 'report_amended'; order_no: string; report_id: string; read: boolean; at: string }> };
    recent: DoctorOrder[];
}

/** Home of the referring doctor: how many, what is new, the latest ready reports. */
export default function DoctorDashboard({ referrer, counts, notifications, recent }: Props) {
    const { t } = useI18n();
    const [allNotices, setAllNotices] = useState(false);
    const notices = allNotices ? notifications.items : notifications.items.slice(0, 3);
    return (
        <DoctorShell title={t('dp.nav.home')} active="home">
            <h1 className="text-[24px] leading-8 font-bold tracking-tight text-ink">{referrer.name}</h1>

            <div className="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label={t('dp.tile.ready')} value={<span data-testid="tile-ready">{counts.ready}</span>} href="/doctor/orders?stage=ready" />
                <Stat label={t('dp.tile.orders')} value={<span data-testid="tile-orders">{counts.total}</span>} href="/doctor/orders" />
                <Stat label={t('dp.tile.patients')} value={<span data-testid="tile-patients">{counts.patients}</span>} />
                <Stat label={t('dp.tile.unread')} value={<span data-testid="tile-unread">{notifications.unread}</span>} />
            </div>

            {notifications.items.length > 0 ? (
                <section className="mt-6" aria-labelledby="notices-h">
                    <div className="mb-2 flex min-h-8 items-center justify-between gap-3 px-1">
                        <h2 id="notices-h" className="text-[15px] font-semibold text-ink">{t('dp.notices')}</h2>
                        {notifications.unread > 0 ? <Button size="sm" variant="ghost" onClick={() => router.post('/doctor/notifications/read', {}, { preserveScroll: true })} data-testid="notices-read-all">{t('dp.notices.readAll')}</Button> : null}
                    </div>
                    <Card className="overflow-hidden">
                        <ul className="divide-y divide-line" data-testid="doctor-notices">
                            {notices.map((n) => (
                                <li key={n.id}>
                                    <a href={`/doctor/reports/${n.report_id}/pdf`} className="flex min-h-12 items-center gap-3 px-4 py-2 text-[14px] hover:bg-hover sm:px-5">
                                        <span className={cn('size-2 shrink-0 rounded-full', n.read ? 'bg-active' : 'bg-accent')} aria-hidden />
                                        <span className={cn('min-w-0 flex-1', n.read ? 'text-ink-2' : 'font-medium text-ink')}>{t(n.kind === 'report_amended' ? 'dp.notice.amended' : 'dp.notice.ready')} · <span className="ltr-iso">{n.order_no}</span></span>
                                        <span className="shrink-0 text-[12px] text-ink-3">{formatDate(n.at)}</span>
                                    </a>
                                </li>
                            ))}
                        </ul>
                        {notices.length < notifications.items.length ? <button type="button" onClick={() => setAllNotices(true)} className="min-h-11 w-full border-t border-line text-[13px] font-medium text-accent hover:bg-hover">{t('dp.seeAll')}</button> : null}
                    </Card>
                </section>
            ) : null}

            <section className="mt-6" aria-labelledby="recent-h">
                <div className="mb-2 flex min-h-8 items-center justify-between gap-3 px-1">
                    <h2 id="recent-h" className="text-[15px] font-semibold text-ink">{t('dp.recentReady')}</h2>
                    {recent.length > 0 ? <LinkButton href="/doctor/orders" size="sm" variant="ghost">{t('dp.seeAll')}</LinkButton> : null}
                </div>
                <Card className="overflow-hidden">
                    {recent.length === 0 ? <EmptyState icon={FileCheck2} title={t('dp.recentReady.none')} description={t('dp.recentReady.noneHint')} /> : <ul className="divide-y divide-line">{recent.map((o) => <OrderRow key={o.id} order={o} />)}</ul>}
                </Card>
            </section>
        </DoctorShell>
    );
}
