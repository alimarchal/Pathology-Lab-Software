import { useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Checkbox, SettingRow, SettingsGroup, Switch, controlClass, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface Props { range_bar: boolean; trend_chart: boolean; smart_page: boolean; feedback: { enabled: boolean; days: number }; glossary: { version: string; review_status: string; count: number } }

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
        <AppLayout title={t('rx.title')} narrow>
            <div className="flex flex-col gap-6" data-testid="report-extras">
                <SettingsGroup footer={t('rx.aiNote')}>
                    <SettingRow inline label={t('rx.bar')} help={t('rx.barHint')}><Switch checked={s.range_bar} onChange={(v) => void save({ range_bar: v })} label={t('rx.bar')} data-testid="rx-bar" /></SettingRow>
                    <SettingRow inline label={t('rx.trend')} help={t('rx.trendHint')}><Switch checked={s.trend_chart} onChange={(v) => void save({ trend_chart: v })} label={t('rx.trend')} data-testid="rx-trend" /></SettingRow>
                    <SettingRow inline label={t('rx.smart')} help={t('rx.smartHint')}><Switch checked={s.smart_page} onChange={(v) => void save({ smart_page: v, glossary_reviewed: v ? reviewed : false })} label={t('rx.smart')} data-testid="rx-smart" /></SettingRow>
                    {!s.smart_page ? (
                        <div className="flex flex-col gap-2 px-4 py-3 sm:px-5">
                            <p className="flex flex-wrap items-center gap-2 text-[12.5px] text-ink-3"><Badge tone="warning">{t('rx.draft')}</Badge>{t('rx.glossary', { n: s.glossary.count, v: s.glossary.version })}</p>
                            <Checkbox label={t('rx.reviewed')} checked={reviewed} onChange={(e) => setReviewed(e.target.checked)} data-testid="rx-reviewed" />
                        </div>
                    ) : null}
                    <SettingRow inline label={t('rx.feedback')} help={t('rx.feedbackHint')}><Switch checked={s.feedback.enabled} onChange={(v) => void save({ feedback_enabled: v, feedback_days: Number(days) || 14 })} label={t('rx.feedback')} data-testid="rx-feedback" /></SettingRow>
                    {s.feedback.enabled ? (
                        <SettingRow label={t('rx.days')}>
                            <div className="flex gap-2"><input aria-label={t('rx.days')} type="number" min={1} max={90} value={days} onChange={(e) => setDays(e.target.value)} className={controlClass} /><Button className="h-10" loading={busy} disabled={days === String(s.feedback.days)} onClick={() => void save({ feedback_days: Number(days) || 14 })}>{t('rx.save')}</Button></div>
                        </SettingRow>
                    ) : null}
                </SettingsGroup>
            </div>
        </AppLayout>
    );
}
