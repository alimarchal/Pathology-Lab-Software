import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, Gauge, Settings as Cog } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, EmptyState, LinkButton, Stat, Table, type Column } from '@/components/ui';
import type { AiUsage } from '@/lib/ai/types';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

type ProviderRow = AiUsage['by_provider'][number];

const usd = (n: number): string => `$${n.toFixed(n >= 100 ? 0 : 2)}`;
const num = (n: number): string => n.toLocaleString('en-GB');
const usd4 = (n: number): string => `$${n.toFixed(4)}`;

function shiftMonth(month: string, delta: number): string {
    const [y, m] = month.split('-').map(Number) as [number, number];
    const d = new Date(y, m - 1 + delta, 1);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}

function monthName(month: string, locale: string): string {
    const [y, m] = month.split('-').map(Number) as [number, number];
    return new Intl.DateTimeFormat(locale === 'ur' ? 'ur-PK-u-nu-latn' : 'en-GB', { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1));
}

/** Requests, estimated cost against the monthly budget and the split by provider/model for one month, plus the last six months. */
export default function AiUsagePage({ usage }: { usage: AiUsage }) {
    const { t, locale } = useI18n();
    const [history, setHistory] = useState<AiUsage[]>([]);
    const pct = usage.budget_used_percent ?? 0;
    const tone = pct >= 100 ? 'danger' : pct >= 80 ? 'warning' : 'success';
    const go = (month: string) => router.get('/lab/ai/usage', { month }, { preserveScroll: true });
    const thisMonth = usage.month;

    useEffect(() => {
        let alive = true;
        const months = Array.from({ length: 6 }, (_, i) => shiftMonth(thisMonth, i - 5));
        void Promise.all(months.map((m) => api.get<{ usage: AiUsage }>('/lab/ai/usage', { month: m }).then((r) => r.usage).catch(() => null))).then((rows) => {
            if (alive) setHistory(rows.filter((r): r is AiUsage => r !== null));
        });
        return () => {
            alive = false;
        };
    }, [thisMonth]);

    const cols: Column<ProviderRow>[] = [
        { key: 'provider', header: t('ai.usage.provider'), cell: (r) => <span className="font-medium">{r.provider}</span> },
        { key: 'model', header: t('ai.usage.model'), cell: (r) => <span className="ltr-iso text-ink-2">{r.model}</span> },
        { key: 'calls', header: t('ai.usage.okCalls'), align: 'right', cell: (r) => <span className="ltr-iso tabular-nums">{r.ok_calls}/{r.calls}</span> },
        { key: 'tokens', header: t('ai.usage.tokens'), align: 'right', cell: (r) => <span className="ltr-iso tabular-nums">{r.tokens_in.toLocaleString('en-GB')} / {r.tokens_out.toLocaleString('en-GB')}</span> },
        { key: 'cost', header: t('ai.usage.cost'), align: 'right', cell: (r) => <span className="ltr-iso tabular-nums">{usd4(r.cost_estimate)}</span> },
    ];
    const hcols: Column<AiUsage>[] = [
        { key: 'm', header: t('ai.usage.month'), cell: (r) => <button type="button" className="font-medium text-accent hover:underline" onClick={() => go(r.month)}>{monthName(r.month, locale)}</button> },
        { key: 'a', header: t('ai.usage.analyses'), align: 'right', cell: (r) => <span className="ltr-iso tabular-nums">{r.analyses.total}</span> },
        { key: 'c', header: t('ai.usage.cost'), align: 'right', cell: (r) => <span className="ltr-iso tabular-nums">{usd(r.cost_estimate_usd)}</span> },
        { key: 'p', header: t('ai.usage.ofBudget'), align: 'right', cell: (r) => <span className="ltr-iso tabular-nums">{r.budget_used_percent ?? 0}%</span> },
    ];

    return (
        <AppLayout
            title={t('ai.usage.title')}
            actions={<LinkButton href="/lab/ai/settings" icon={<Cog className="size-4" aria-hidden />}>{t('ai.settings.title')}</LinkButton>}
        >
            <div className="mb-4 flex flex-wrap items-center gap-2">
                <Button size="sm" icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} onClick={() => go(shiftMonth(thisMonth, -1))} aria-label={t('ai.usage.prev')} />
                <h2 className="min-w-40 text-center text-[17px] font-semibold text-ink" data-testid="usage-month">{monthName(thisMonth, locale)}</h2>
                <Button size="sm" icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} onClick={() => go(shiftMonth(thisMonth, 1))} aria-label={t('ai.usage.next')} />
            </div>

                <Card className="mb-4 px-5 py-4" data-testid="usage-budget">
                    <p className="text-[13px] font-medium text-ink-3">{t('ai.usage.estimated')}</p>
                    <p className="mt-1 flex flex-wrap items-baseline gap-x-3 text-ink">
                        <span className="ltr-iso text-[28px] font-semibold tracking-tight tabular-nums">{usd(usage.cost_estimate_usd)}</span>
                        <span className="text-[15px] text-ink-2">{t('ai.usage.ofBudgetOf', { budget: usd(usage.monthly_budget_usd) })}</span>
                        {usage.budget_used_percent !== null ? <Badge tone={tone}>{usage.budget_used_percent}%</Badge> : null}
                    </p>
                    <div role="progressbar" aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.min(100, Math.round(pct))} aria-label={t('ai.usage.budgetBar')} className="mt-3 h-2 overflow-hidden rounded-full bg-active">
                        <div className={cn('h-full rounded-full transition-[width]', tone === 'danger' ? 'bg-danger-solid' : tone === 'warning' ? 'bg-[var(--warning)]' : 'bg-accent-solid')} style={{ width: `${Math.min(100, pct)}%` }} />
                    </div>
                    {pct >= 100 ? <p role="alert" className="mt-3 text-[13px] font-medium text-danger">{t('ai.usage.exceeded')}</p> : null}
                    <p className="mt-2 text-[12px] text-ink-3">{t('ai.usage.note')}</p>
                </Card>
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4" data-testid="usage-requests">
                <Stat label={t('ai.usage.analyses')} value={num(usage.analyses.total)} hint={`${num(usage.analyses.done)} ${t('ai.usage.done')}`} />
                <Stat label={t('ai.usage.failed')} value={num(usage.analyses.failed)} />
                <Stat label={t('ai.usage.calls')} value={num(usage.calls)} />
                <Stat label={t('ai.usage.tokens')} value={<span className="ltr-iso">{num(usage.tokens_in)} / {num(usage.tokens_out)}</span>} />
            </div>

            <h2 className="mb-2 px-1 text-[15px] font-semibold text-ink">{t('ai.usage.byProvider')}</h2>
            <Card className="overflow-hidden">
                {usage.by_provider.length === 0 ? <EmptyState icon={Gauge} title={t('ai.usage.empty')} /> : <Table columns={cols} rows={usage.by_provider} rowKey={(r) => `${r.provider}|${r.model}`} caption={t('ai.usage.byProvider')} />}
            </Card>

            {history.length > 0 ? (
                <>
                    <h2 className="mt-6 mb-2 px-1 text-[15px] font-semibold text-ink">{t('ai.usage.history')}</h2>
                    <Card className="overflow-hidden">
                        <Table columns={hcols} rows={[...history].reverse()} rowKey={(r) => r.month} caption={t('ai.usage.history')} />
                    </Card>
                </>
            ) : null}
        </AppLayout>
    );
}
