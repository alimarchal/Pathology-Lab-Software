import { router } from '@inertiajs/react';
import { Bell, ClipboardList, FileCheck2, Users } from 'lucide-react';
import { Card, EmptyState } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { OrderRow } from '@/components/doctor/OrderRow';
import type { DoctorOrder, DoctorProfile, StageCounts } from '@/components/doctor/types';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Props {
    referrer: DoctorProfile;
    counts: StageCounts;
    monthly: Array<{ month: string; orders: number; patients: number }>;
    notifications: { unread: number; items: Array<{ id: string; kind: 'report_ready' | 'report_amended'; order_no: string; report_id: string; read: boolean; at: string }> };
    recent: DoctorOrder[];
}

function Tile({ icon: Icon, label, value, testid }: { icon: typeof Users; label: string; value: number; testid: string }) {
    return (
        <Card className="flex items-center gap-3 p-4">
            <div className="grid size-10 shrink-0 place-items-center rounded-xl bg-accent-soft text-accent"><Icon className="size-5" aria-hidden /></div>
            <div className="min-w-0"><p className="text-[24px] leading-7 font-semibold text-ink" data-testid={testid}>{value}</p><p className="truncate text-[13px] text-ink-3">{label}</p></div>
        </Card>
    );
}

export default function DoctorDashboard({ referrer, counts, monthly, notifications, recent }: Props) {
    const { t } = useI18n();
    const max = Math.max(1, ...monthly.map((m) => m.orders));
    return (
        <DoctorShell title={t('dp.nav.home')} active="home">
            <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('dp.hello', { name: referrer.name })}</h1>
            <p className="mt-1 text-[14px] text-ink-3">{t('dp.dashboard.subtitle')}</p>

            <div className="mt-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Tile icon={Users} label={t('dp.tile.patients')} value={counts.patients} testid="tile-patients" />
                <Tile icon={ClipboardList} label={t('dp.tile.orders')} value={counts.total} testid="tile-orders" />
                <Tile icon={FileCheck2} label={t('dp.tile.ready')} value={counts.ready} testid="tile-ready" />
                <Tile icon={Bell} label={t('dp.tile.unread')} value={notifications.unread} testid="tile-unread" />
            </div>

            <div className="mt-8 grid gap-6 lg:grid-cols-2">
                <section aria-labelledby="notices-h">
                    <div className="mb-3 flex items-center justify-between gap-3">
                        <h2 id="notices-h" className="text-[17px] font-semibold text-ink">{t('dp.notices')}</h2>
                        {notifications.unread > 0 ? <button type="button" className="text-[13px] font-medium text-accent" onClick={() => router.post('/doctor/notifications/read', {}, { preserveScroll: true })} data-testid="notices-read-all">{t('dp.notices.readAll')}</button> : null}
                    </div>
                    {notifications.items.length === 0 ? (
                        <Card><EmptyState icon={Bell} title={t('dp.notices.none')} description={t('dp.notices.noneHint')} /></Card>
                    ) : (
                        <ul className="flex flex-col gap-2" data-testid="doctor-notices">
                            {notifications.items.map((n) => (
                                <li key={n.id} className={cn('flex items-center gap-3 rounded-xl bg-surface px-4 py-3 text-[14px] shadow-sm', !n.read && 'ring-1 ring-accent/40')}>
                                    <span className={cn('size-2 shrink-0 rounded-full', n.read ? 'bg-active' : 'bg-accent')} aria-hidden />
                                    <span className="min-w-0 flex-1">{t(n.kind === 'report_amended' ? 'dp.notice.amended' : 'dp.notice.ready', { order: n.order_no })}<span className="block text-[12px] text-ink-3">{formatDate(n.at, true)}</span></span>
                                    <a href={`/doctor/reports/${n.report_id}/pdf`} className="shrink-0 text-[13px] font-medium text-accent">{t('dp.download')}</a>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <section aria-labelledby="monthly-h">
                    <h2 id="monthly-h" className="mb-3 text-[17px] font-semibold text-ink">{t('dp.monthly')}</h2>
                    <Card className="p-4">
                        <ul className="flex flex-col gap-2" data-testid="doctor-monthly">
                            {monthly.map((m) => (
                                <li key={m.month} className="flex items-center gap-3 text-[13px]">
                                    <span className="ltr-iso w-16 shrink-0 text-ink-3">{m.month}</span>
                                    <span className="h-2.5 min-w-0 flex-1 rounded-full bg-active"><span className="block h-2.5 rounded-full bg-accent" style={{ width: `${Math.round((m.orders / max) * 100)}%` }} /></span>
                                    <span className="w-24 shrink-0 text-end text-ink-2">{t('dp.monthly.row', { orders: m.orders, patients: m.patients })}</span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                </section>
            </div>

            <h2 className="mt-8 mb-3 text-[17px] font-semibold text-ink">{t('dp.recentReady')}</h2>
            {recent.length === 0 ? <Card><EmptyState icon={FileCheck2} title={t('dp.recentReady.none')} description={t('dp.recentReady.noneHint')} /></Card> : <ul className="flex flex-col gap-3">{recent.map((o) => <OrderRow key={o.id} order={o} />)}</ul>}
        </DoctorShell>
    );
}
