import { useEffect, useState } from 'react';
import { LineChart } from 'lucide-react';
import { Card, EmptyState, Select } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { TrendChart, type TrendPoint } from '@/components/trends/TrendChart';

interface Trendable { id: string; name: string; test: string; unit: string | null; values: number }
interface Series { parameter: { name: string; unit: string | null }; points: TrendPoint[]; reference: { low: number | null; high: number | null }; converted?: number; excluded?: number }

/** List of parameters with at least two numeric results, and the chart of the chosen one. `base` is the JSON endpoint prefix (portal or staff). */
export function TrendsPanel({ base, testId = 'trends-panel' }: { base: string; testId?: string }) {
    const { t } = useI18n();
    const [list, setList] = useState<Trendable[] | null>(null);
    const [sel, setSel] = useState('');
    const [series, setSeries] = useState<Series | null>(null);

    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: Trendable[] }>(base, undefined, ac.signal).then((r) => { setList(r.data); if (r.data[0]) setSel(r.data[0].id); }).catch(() => setList([]));
        return () => ac.abort();
    }, [base]);
    useEffect(() => {
        if (!sel) return;
        const ac = new AbortController();
        api.get<{ data: Series }>(`${base}/${sel}`, { limit: 12 }, ac.signal).then((r) => setSeries(r.data)).catch(() => setSeries(null));
        return () => ac.abort();
    }, [base, sel]);

    if (list === null) return <Card className="p-5" aria-busy="true"><p className="text-[14px] text-ink-3">{t('tr.loading')}</p></Card>;
    if (list.length === 0) return <Card data-testid={testId}><EmptyState icon={LineChart} title={t('tr.none')} description={t('tr.noneHint')} /></Card>;
    return (
        <Card className="p-5 sm:p-6" data-testid={testId}>
            <h2 className="text-[17px] font-semibold text-ink">{t('tr.title')}</h2>
            <p className="mt-1 text-[13px] text-ink-3">{t('tr.subtitle')}</p>
            <div className="mt-4 max-w-md"><Select label={t('tr.parameter')} value={sel} onChange={(e) => setSel(e.target.value)} data-testid="trend-select" options={list.map((p) => ({ value: p.id, label: `${p.name} (${p.test}, ${p.values})` }))} /></div>
            <div className="mt-5">
                {series ? <TrendChart name={series.parameter.name} unit={series.points[series.points.length - 1]?.unit ?? series.parameter.unit} points={series.points} low={series.reference.low} high={series.reference.high} /> : null}
                {series && (series.converted ?? 0) > 0 ? <p className="mt-2 text-[12px] text-ink-3">{t('tr.converted', { n: series.converted ?? 0 })}</p> : null}
                {series && (series.excluded ?? 0) > 0 ? <p className="mt-2 text-[12px] text-warning">{t('tr.excluded', { n: series.excluded ?? 0 })}</p> : null}
            </div>
        </Card>
    );
}
