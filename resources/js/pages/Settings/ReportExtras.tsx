import { useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Input, Switch, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface Props { range_bar: boolean; trend_chart: boolean; smart_page: boolean; feedback: { enabled: boolean; days: number }; glossary: { version: string; review_status: string; count: number } }

function Row({ title, hint, on, onChange, id, children }: { title: string; hint: string; on: boolean; onChange: (v: boolean) => void; id: string; children?: React.ReactNode }) {
    return (
        <div className="flex items-start gap-4 py-4">
            <div className="min-w-0 flex-1"><p className="text-[15px] font-medium text-ink">{title}</p><p className="mt-0.5 text-[13px] text-ink-3">{hint}</p>{children}</div>
            <Switch checked={on} onChange={onChange} label={title} data-testid={id} />
        </div>
    );
}

/** Settings > Report extras: four optional features, all off until a lab switches them on. */
export default function ReportExtras(props: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [s, setS] = useState(props);
    const [reviewed, setReviewed] = useState(false);
    const [days, setDays] = useState(String(props.feedback.days));
    const [busy, setBusy] = useState(false);

    const save = async (body: Record<string, unknown>) => {
        setBusy(true);
        try {
            const r = await api.put<{ data: Props }>('/settings/report-extras', body);
            setS(r.data);
            toast.success(t('rx.saved'));
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <AppLayout title={t('rx.title')}>
            <div className="mx-auto max-w-[760px]">
                <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('rx.title')}</h1>
                <p className="mt-1 text-[14px] text-ink-3">{t('rx.subtitle')}</p>
                <Card className="mt-5 divide-y divide-line px-5" data-testid="report-extras">
                    <Row id="rx-bar" title={t('rx.bar')} hint={t('rx.barHint')} on={s.range_bar} onChange={(v) => void save({ range_bar: v })} />
                    <Row id="rx-trend" title={t('rx.trend')} hint={t('rx.trendHint')} on={s.trend_chart} onChange={(v) => void save({ trend_chart: v })} />
                    <Row id="rx-smart" title={t('rx.smart')} hint={t('rx.smartHint')} on={s.smart_page} onChange={(v) => void save({ smart_page: v, glossary_reviewed: v ? reviewed : false })}>
                        <div className="mt-3 rounded-xl bg-warning-soft p-3 text-[13px] text-ink-2">
                            <div className="flex flex-wrap items-center gap-2"><Badge tone="warning">{t('rx.draft')}</Badge><span>{t('rx.glossary', { n: s.glossary.count, v: s.glossary.version })}</span></div>
                            <label className="mt-2 flex items-start gap-2"><input type="checkbox" className="mt-1 size-4" checked={reviewed} onChange={(e) => setReviewed(e.target.checked)} data-testid="rx-reviewed" /><span>{t('rx.reviewed')}</span></label>
                        </div>
                    </Row>
                    <Row id="rx-feedback" title={t('rx.feedback')} hint={t('rx.feedbackHint')} on={s.feedback.enabled} onChange={(v) => void save({ feedback_enabled: v, feedback_days: Number(days) || 14 })}>
                        <div className="mt-3 flex max-w-xs items-end gap-2"><Input label={t('rx.days')} type="number" min={1} max={90} value={days} onChange={(e) => setDays(e.target.value)} /><Button variant="secondary" loading={busy} onClick={() => void save({ feedback_days: Number(days) || 14 })}>{t('rx.save')}</Button></div>
                    </Row>
                </Card>
                <p className="mt-4 text-[13px] text-ink-3">{t('rx.aiNote')}</p>
            </div>
        </AppLayout>
    );
}
