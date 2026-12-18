import { router } from '@inertiajs/react';
import { MessageSquareHeart, Star } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Card, EmptyState, Select } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

interface Summary { days: number; responses: number; average: number | null; asked: number; response_rate: number | null; distribution: number[]; weeks: Array<{ week: string; n: number; avg: number }>; low: Array<{ rating: number; comment: string | null; at: string; branch: string | null }> }
interface Props { enabled: boolean; summary: Summary; branches: Array<{ id: string; name: string }>; filters: { days: number; branch: string | null } }

/** Staff dashboard of patient feedback: average, how many answered, 8-week trend, the spread of ratings and the latest low scores. Ratings carry no patient or order. */
export default function FeedbackIndex({ enabled, summary, branches, filters }: Props) {
    const { t } = useI18n();
    const go = (q: Partial<{ days: number; branch: string }>) => router.get('/feedback', { ...filters, ...q, branch: (q.branch ?? filters.branch) || undefined }, { preserveState: true, replace: true });
    const max = Math.max(1, ...summary.distribution);
    const wmax = 5;
    return (
        <AppLayout title={t('fb.staff.title')}>
            <div className="mx-auto max-w-[1000px]">
                <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('fb.staff.title')}</h1>
                <p className="mt-1 text-[14px] text-ink-3">{t('fb.staff.subtitle')}</p>
                {!enabled ? <Card className="mt-4 p-4"><p className="text-[14px] text-warning">{t('fb.staff.off')}</p></Card> : null}
                <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <Select label={t('fb.staff.period')} value={String(filters.days)} onChange={(e) => go({ days: Number(e.target.value) })} options={[30, 90, 365].map((d) => ({ value: String(d), label: t('fb.staff.days', { n: d }) }))} />
                    <Select label={t('fb.staff.branch')} value={filters.branch ?? ''} onChange={(e) => go({ branch: e.target.value })} options={[{ value: '', label: t('fb.staff.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} />
                </div>
                <div className="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="feedback-tiles">
                    <Card className="p-4"><p className="text-[13px] text-ink-3">{t('fb.staff.average')}</p><p className="mt-1 flex items-center gap-1.5 text-[26px] font-semibold text-ink"><Star className="size-5 fill-current text-warning" aria-hidden /><span className="ltr-iso" data-testid="feedback-average">{summary.average === null ? '-' : summary.average.toFixed(1)}</span></p></Card>
                    <Card className="p-4"><p className="text-[13px] text-ink-3">{t('fb.staff.responses')}</p><p className="mt-1 text-[26px] font-semibold text-ink"><span className="ltr-iso">{summary.responses}</span></p></Card>
                    <Card className="p-4"><p className="text-[13px] text-ink-3">{t('fb.staff.asked')}</p><p className="mt-1 text-[26px] font-semibold text-ink"><span className="ltr-iso">{summary.asked}</span></p></Card>
                    <Card className="p-4"><p className="text-[13px] text-ink-3">{t('fb.staff.rate')}</p><p className="mt-1 text-[26px] font-semibold text-ink"><span className="ltr-iso">{summary.response_rate === null ? '-' : `${summary.response_rate}%`}</span></p></Card>
                </div>
                <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <Card className="p-5"><h2 className="text-[16px] font-semibold text-ink">{t('fb.staff.spread')}</h2>
                        <ul className="mt-3 flex flex-col gap-2">{[5, 4, 3, 2, 1].map((s) => (
                            <li key={s} className="flex items-center gap-3 text-[13px]"><span className="w-12 shrink-0 text-ink-2">{s} <Star className="inline size-3.5 fill-current text-warning" aria-hidden /></span>
                                <span className="h-3 flex-1 overflow-hidden rounded-full bg-surface-2"><span className="block h-full rounded-full bg-accent-solid" style={{ width: `${((summary.distribution[s - 1] ?? 0) / max) * 100}%` }} /></span>
                                <span className="ltr-iso w-8 text-end text-ink-2">{summary.distribution[s - 1] ?? 0}</span></li>
                        ))}</ul></Card>
                    <Card className="p-5"><h2 className="text-[16px] font-semibold text-ink">{t('fb.staff.trend')}</h2>
                        {summary.weeks.length === 0 ? <p className="mt-3 text-[14px] text-ink-3">{t('fb.staff.noTrend')}</p> : (
                            <ul className="mt-3 flex flex-col gap-2" data-testid="feedback-weeks">{summary.weeks.slice(-8).map((w) => (
                                <li key={w.week} className="flex items-center gap-3 text-[13px]"><span className="w-24 shrink-0 text-ink-3">{formatDate(w.week)}</span>
                                    <span className="h-3 flex-1 overflow-hidden rounded-full bg-surface-2"><span className="block h-full rounded-full bg-success" style={{ width: `${(w.avg / wmax) * 100}%` }} /></span>
                                    <span className="ltr-iso w-16 text-end text-ink-2">{w.avg.toFixed(1)} ({w.n})</span></li>
                            ))}</ul>
                        )}</Card>
                </div>
                <h2 className="mt-6 mb-3 text-[17px] font-semibold text-ink">{t('fb.staff.low')}</h2>
                {summary.low.length === 0 ? <Card><EmptyState icon={MessageSquareHeart} title={t('fb.staff.noLow')} description={t('fb.staff.noLowHint')} /></Card> : (
                    <ul className="flex flex-col gap-3" data-testid="feedback-low">{summary.low.map((l, i) => (
                        <li key={l.at + i}><Card className="p-4"><div className="flex flex-wrap items-center gap-2"><Badge tone="danger">{l.rating} / 5</Badge><span className="text-[13px] text-ink-3">{formatDate(l.at)}{l.branch ? ` · ${l.branch}` : ''}</span></div>
                            <p className="mt-2 text-[14px] text-ink">{l.comment ?? t('fb.staff.noComment')}</p></Card></li>
                    ))}</ul>
                )}
            </div>
        </AppLayout>
    );
}
