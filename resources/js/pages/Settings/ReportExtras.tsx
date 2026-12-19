import { useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Checkbox, Input, Switch, useToast } from '@/components/ui';
import { SaveBar, SettingsSection, SettingsShell } from '@/components/settings';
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

    const daysDirty = String(s.feedback.days) !== days;

    return (
        <AppLayout title={t('rx.title')}>
            <SettingsShell title={t('rx.title')} description={t('rx.subtitle')}>
                <div className="flex flex-col gap-6" data-testid="report-extras">
                    <SettingsSection title={t('rx.bar')} description={t('rx.barHint')}>
                        <div className="flex justify-end"><Switch checked={s.range_bar} onChange={(v) => void save({ range_bar: v })} label={t('rx.bar')} data-testid="rx-bar" /></div>
                    </SettingsSection>
                    <SettingsSection title={t('rx.trend')} description={t('rx.trendHint')}>
                        <div className="flex justify-end"><Switch checked={s.trend_chart} onChange={(v) => void save({ trend_chart: v })} label={t('rx.trend')} data-testid="rx-trend" /></div>
                    </SettingsSection>
                    <SettingsSection title={t('rx.smart')} description={t('rx.smartHint')}>
                        <div className="flex flex-col gap-3">
                            <div className="flex justify-end"><Switch checked={s.smart_page} onChange={(v) => void save({ smart_page: v, glossary_reviewed: v ? reviewed : false })} label={t('rx.smart')} data-testid="rx-smart" /></div>
                            <div className="mt-3 rounded-xl bg-warning-soft p-3 text-[13px] text-ink-2">
                                <div className="flex flex-wrap items-center gap-2"><Badge tone="warning">{t('rx.draft')}</Badge><span>{t('rx.glossary', { n: s.glossary.count, v: s.glossary.version })}</span></div>
                                <Checkbox className="mt-2" label={t('rx.reviewed')} checked={reviewed} onChange={(e) => setReviewed(e.target.checked)} data-testid="rx-reviewed" />
                            </div>
                        </div>
                    </SettingsSection>
                    <SettingsSection title={t('rx.feedback')} description={t('rx.feedbackHint')}>
                        <div className="flex flex-col gap-4">
                            <div className="flex justify-end"><Switch checked={s.feedback.enabled} onChange={(v) => void save({ feedback_enabled: v, feedback_days: Number(days) || 14 })} label={t('rx.feedback')} data-testid="rx-feedback" /></div>
                            <div className="max-w-xs"><Input label={t('rx.days')} type="number" min={1} max={90} value={days} onChange={(e) => setDays(e.target.value)} /></div>
                        </div>
                    </SettingsSection>
                    <p className="text-[13px] text-ink-3">{t('rx.aiNote')}</p>
                    <SaveBar dirty={daysDirty} busy={busy} onSave={() => void save({ feedback_days: Number(days) || 14 })} onDiscard={() => setDays(String(s.feedback.days))} />
                </div>
            </SettingsShell>
        </AppLayout>
    );
}
