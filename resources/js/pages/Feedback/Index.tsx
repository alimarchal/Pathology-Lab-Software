import { router } from '@inertiajs/react';
import { MessageSquareHeart, Star } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Badge, Card, EmptyState, Select, Stat } from '@/components/ui';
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
        <SettingsLayout wide
            title={t('fb.staff.title')}
            subtitle={t('fb.staff.subtitle')}
            actions={
                <div className="flex flex-wrap items-end gap-2">
                    <div className="w-40"><Select label={t('fb.staff.period')} value={String(filters.days)} onChange={(e) => go({ days: Number(e.target.value) })} options={[30, 90, 365].map((d) => ({ value: String(d), label: t('fb.staff.days', { n: d }) }))} /></div>
                    {branches.length > 1 || filters.branch ? <div className="w-44"><Select label={t('fb.staff.branch')} value={filters.branch ?? ''} onChange={(e) => go({ branch: e.target.value })} options={[{ value: '', label: t('fb.staff.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} /></div> : null}
                </div>
            }
        >
            <div className="flex flex-col gap-5">
                {!enabled ? <p role="note" className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('fb.staff.off')}</p> : null}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="feedback-tiles">
                    <Stat label={t('fb.staff.average')} value={<span className="ltr-iso" data-testid="feedback-average">{summary.average === null ? '-' : summary.average.toFixed(1)}</span>} />
                    <Stat label={t('fb.staff.responses')} value={summary.responses} />
                    <Stat label={t('fb.staff.asked')} value={summary.asked} />
                    <Stat label={t('fb.staff.rate')} value={<span className="ltr-iso">{summary.response_rate === null ? '-' : `${summary.response_rate}%`}</span>} />
                </div>
                <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-2">
                    <Card className="p-5"><h2 className="text-[15px] font-semibold text-ink">{t('fb.staff.spread')}</h2>
                        <ul className="mt-3 flex flex-col gap-2">{[5, 4, 3, 2, 1].map((s) => (
                            <li key={s} className="flex items-center gap-3 text-[13px]"><span className="w-12 shrink-0 text-ink-2">{s} <Star className="inline size-3.5 fill-current text-warning" aria-hidden /></span>
                                <span className="h-2 flex-1 overflow-hidden rounded-full bg-surface-2"><span className="block h-full rounded-full bg-accent-solid" style={{ width: `${((summary.distribution[s - 1] ?? 0) / max) * 100}%` }} /></span>
                                <span className="ltr-iso w-8 text-end text-ink-2">{summary.distribution[s - 1] ?? 0}</span></li>
                        ))}</ul></Card>
                    <Card className="p-5"><h2 className="text-[15px] font-semibold text-ink">{t('fb.staff.trend')}</h2>
                        {summary.weeks.length === 0 ? <p className="mt-3 text-[14px] text-ink-3">{t('fb.staff.noTrend')}</p> : (
                            <ul className="mt-3 flex flex-col gap-2" data-testid="feedback-weeks">{summary.weeks.slice(-8).map((w) => (
                                <li key={w.week} className="flex items-center gap-3 text-[13px]"><span className="w-24 shrink-0 text-ink-3">{formatDate(w.week)}</span>
                                    <span className="h-2 flex-1 overflow-hidden rounded-full bg-surface-2"><span className="block h-full rounded-full bg-success" style={{ width: `${(w.avg / wmax) * 100}%` }} /></span>
                                    <span className="ltr-iso w-16 text-end text-ink-2">{w.avg.toFixed(1)} ({w.n})</span></li>
                            ))}</ul>
                        )}</Card>
                </div>
                <Card className="p-5">
                    <h2 className="text-[15px] font-semibold text-ink">{t('fb.staff.low')}</h2>
                    {summary.low.length === 0 ? <EmptyState icon={MessageSquareHeart} title={t('fb.staff.noLow')} description={t('fb.staff.noLowHint')} /> : (
                        <ul className="mt-2 divide-y divide-line" data-testid="feedback-low">{summary.low.map((l, i) => (
                            <li key={l.at + i} className="flex flex-wrap items-start gap-x-3 gap-y-1 py-2.5">
                                <Badge tone="danger">{l.rating} / 5</Badge>
                                <p className="min-w-40 flex-1 text-[14px] text-ink">{l.comment ?? t('fb.staff.noComment')}</p>
                                <span className="text-[13px] text-ink-3">{formatDate(l.at)}{l.branch ? ` · ${l.branch}` : ''}</span>
                            </li>
                        ))}</ul>
                    )}
                </Card>
            </div>
        </SettingsLayout>
    );
}
