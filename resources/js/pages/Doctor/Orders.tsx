import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ClipboardList, Search } from 'lucide-react';
import { Button, Card, EmptyState, Tabs } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { OrderRow } from '@/components/doctor/OrderRow';
import type { DoctorOrder, StageCounts } from '@/components/doctor/types';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Props {
    orders: DoctorOrder[];
    meta: { current: number; last: number; total: number };
    filters: { stage: string; q: string };
    counts: StageCounts;
}

const STAGES = ['', 'booked', 'collected', 'processing', 'ready', 'cancelled'] as const;

export default function DoctorOrders({ orders, meta, filters, counts }: Props) {
    const { t } = useI18n();
    const [q, setQ] = useState(filters.q);
    const stage = STAGES.find((s) => s === filters.stage) ?? '';
    const go = (params: Record<string, string | number>) => router.get('/doctor/orders', Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== 0)), { preserveScroll: true, preserveState: true });
    return (
        <DoctorShell title={t('dp.nav.orders')} active="orders">
            <h1 className="text-[24px] leading-8 font-bold tracking-tight text-ink">{t('dp.orders.title')}</h1>

            <Card className="mt-4 overflow-hidden">
                <div className="flex flex-col gap-3 border-b border-line px-4 py-4 sm:px-5">
                    <form className="flex gap-2 sm:max-w-md" onSubmit={(e) => { e.preventDefault(); go({ stage: filters.stage, q }); }} role="search">
                        <input type="search" aria-label={t('dp.orders.searchHint')} placeholder={t('dp.orders.searchHint')} value={q} onChange={(e) => setQ(e.target.value)} data-testid="doctor-search"
                            className="h-11 min-w-0 flex-1 rounded-[10px] bg-active px-3 text-base text-ink placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)] sm:h-9 sm:text-sm" />
                        <Button type="submit" className="max-sm:h-11!" icon={<Search className="size-4" aria-hidden />} aria-label={t('dp.orders.searchGo')} data-testid="doctor-search-go" />
                    </form>
                    <div aria-label={t('dp.stage.label')} role="group" className="min-w-0 [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap" data-testid="stage-filter">
                        <Tabs items={STAGES.map((s) => ({ key: s, label: s === '' ? t('dp.stage.all') : t(`dp.stage.${s}` as MessageKey), count: s === '' ? counts.total : counts[s] }))} value={stage} onChange={(s) => go({ stage: s, q })} />
                    </div>
                </div>
                {orders.length === 0 ? <EmptyState icon={ClipboardList} title={t('dp.orders.none')} description={t('dp.orders.noneHint')} /> : <ul className="divide-y divide-line" data-testid="doctor-orders">{orders.map((o) => <OrderRow key={o.id} order={o} />)}</ul>}
            </Card>

            {meta.last > 1 ? (
                <div className="mt-6 flex items-center justify-between gap-3">
                    <Button variant="secondary" disabled={meta.current <= 1} onClick={() => go({ stage: filters.stage, q: filters.q, page: meta.current - 1 })}>{t('dp.prev')}</Button>
                    <span className="text-[13px] text-ink-3">{t('dp.page', { n: meta.current, total: meta.last })}</span>
                    <Button variant="secondary" disabled={meta.current >= meta.last} onClick={() => go({ stage: filters.stage, q: filters.q, page: meta.current + 1 })}>{t('dp.next')}</Button>
                </div>
            ) : null}
        </DoctorShell>
    );
}
