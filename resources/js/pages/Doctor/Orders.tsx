import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ClipboardList, Search } from 'lucide-react';
import { Button, Card, EmptyState, Input } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { OrderRow } from '@/components/doctor/OrderRow';
import type { DoctorOrder, StageCounts } from '@/components/doctor/types';
import { cn } from '@/lib/cn';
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
    const go = (params: Record<string, string | number>) => router.get('/doctor/orders', Object.fromEntries(Object.entries(params).filter(([, v]) => v !== '' && v !== 0)), { preserveScroll: true, preserveState: true });
    return (
        <DoctorShell title={t('dp.nav.orders')} active="orders">
            <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('dp.orders.title')}</h1>
            <p className="mt-1 text-[14px] text-ink-3">{t('dp.orders.subtitle', { n: counts.patients })}</p>

            <form className="mt-4 flex gap-2" onSubmit={(e) => { e.preventDefault(); go({ stage: filters.stage, q }); }} role="search">
                <div className="min-w-0 flex-1"><Input label={t('dp.orders.search')} placeholder={t('dp.orders.searchHint')} value={q} onChange={(e) => setQ(e.target.value)} data-testid="doctor-search" /></div>
                <div className="flex items-end"><Button type="submit" variant="secondary" icon={<Search className="size-4" aria-hidden />} data-testid="doctor-search-go">{t('dp.orders.searchGo')}</Button></div>
            </form>

            <div className="mt-4 flex gap-2 overflow-x-auto pb-1" role="group" aria-label={t('dp.stage.label')}>
                {STAGES.map((s) => (
                    <button key={s || 'all'} type="button" onClick={() => go({ stage: s, q })} aria-pressed={filters.stage === s} data-testid={`stage-filter-${s || 'all'}`}
                        className={cn('inline-flex h-9 shrink-0 items-center gap-1.5 rounded-full px-3.5 text-[13px] font-medium', filters.stage === s ? 'bg-accent-solid text-white' : 'bg-surface text-ink-2 shadow-sm hover:bg-hover')}>
                        {s === '' ? t('dp.stage.all') : t(`dp.stage.${s}` as MessageKey)}<span className="opacity-70">{s === '' ? counts.total : counts[s]}</span>
                    </button>
                ))}
            </div>

            <div className="mt-5">
                {orders.length === 0 ? <Card><EmptyState icon={ClipboardList} title={t('dp.orders.none')} description={t('dp.orders.noneHint')} /></Card> : <ul className="flex flex-col gap-3" data-testid="doctor-orders">{orders.map((o) => <OrderRow key={o.id} order={o} />)}</ul>}
            </div>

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
