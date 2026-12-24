import { useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Checkbox, LinkButton, SettingRow, SelectBox, SettingsGroup, Switch, Textarea, controlClass, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

interface Props { previous_results: number; previous_graph: boolean; print_ai?: boolean; ai_language?: string; ai_note?: { on: boolean; text: string }; ai_warning?: { en: string; ur: string }; ai_active?: boolean; range_bar: boolean; trend_chart: boolean; smart_page: boolean; feedback: { enabled: boolean; days: number }; glossary: { version: string; review_status: string; count: number } }

/** Settings > Report extras: earlier results beside today's (on by default) and four optional features that stay off until a lab switches them on. */
export default function ReportExtras(props: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [s, setS] = useState(props);
    const [reviewed, setReviewed] = useState(false);
    const [days, setDays] = useState(String(props.feedback.days));
    const [busy, setBusy] = useState(false);
    const [note, setNote] = useState(props.ai_note?.text ?? '');
    const [warn, setWarn] = useState(props.ai_warning ?? { en: '', ur: '' });

    // sent only to people who were given the AI settings permission; everybody else has no AI section here
    const ai = s.ai_note && s.ai_warning ? { ...s, print_ai: s.print_ai === true, ai_language: s.ai_language ?? 'both', ai_note: s.ai_note, ai_warning: s.ai_warning } : null;

    const save = async (body: Record<string, unknown>) => {
        setBusy(true);
        try {
            const r = await api.put<{ data: Props }>('/settings/report-extras', body);
            setS(r.data);
            if ('ai_warning' in body && r.data.ai_warning) setWarn(r.data.ai_warning); // an empty text comes back as the standard one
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
                <SettingsGroup title={t('rx.prevTitle')} footer={t('rx.prevNote')}>
                    <SettingRow label={t('rx.prev')} help={t('rx.prevHint')}>
                        <SelectBox aria-label={t('rx.prev')} className={controlClass} value={String(s.previous_results)} disabled={busy} onChange={(e) => void save({ previous_results: Number(e.target.value) })} data-testid="rx-prev">
                            <option value="2">{t('rx.prev2')}</option>
                            <option value="1">{t('rx.prev1')}</option>
                            <option value="0">{t('rx.prev0')}</option>
                        </SelectBox>
                    </SettingRow>
                    {s.previous_results > 0 ? <SettingRow inline label={t('rx.graph')} help={t('rx.graphHint')}><Switch checked={s.previous_graph} onChange={(v) => void save({ previous_graph: v })} label={t('rx.graph')} data-testid="rx-graph" /></SettingRow> : null}
                </SettingsGroup>
                {ai ? (
                <SettingsGroup title={t('rx.aiTitle')} footer={ai.ai_active ? undefined : t('rx.aiOff')} actions={<LinkButton size="sm" href="/lab/ai/settings">{t('rx.aiSetup')}</LinkButton>}>
                    <SettingRow inline label={t('rx.ai')} help={t('rx.aiHint')}><Switch checked={ai.print_ai} onChange={(v) => void save({ print_ai: v })} label={t('rx.ai')} data-testid="rx-ai" /></SettingRow>
                    {ai.print_ai ? (
                        <SettingRow label={t('rx.aiLang')} help={t('rx.aiLangHint')}>
                            <SelectBox aria-label={t('rx.aiLang')} className={controlClass} value={ai.ai_language} disabled={busy} onChange={(e) => void save({ ai_language: e.target.value })} data-testid="rx-ai-lang">
                                <option value="both">{t('rx.aiLang.both')}</option>
                                <option value="ur">{t('rx.aiLang.ur')}</option>
                                <option value="en">{t('rx.aiLang.en')}</option>
                            </SelectBox>
                        </SettingRow>
                    ) : null}
                    {ai.print_ai ? (
                        <div className="flex flex-col gap-3 px-4 py-3 sm:px-5" data-testid="rx-ai-warning">
                            <div><p className="text-[14px] font-medium text-ink">{t('rx.aiWarn')}</p><p className="mt-0.5 text-[12.5px] text-ink-3">{t('rx.aiWarnHint')}</p></div>
                            <Textarea label={t('rx.aiWarnUr')} dir="rtl" lang="ur" rows={3} maxLength={300} value={warn.ur} onChange={(e) => setWarn({ ...warn, ur: e.target.value })} />
                            <Textarea label={t('rx.aiWarnEn')} dir="ltr" lang="en" rows={2} maxLength={300} value={warn.en} onChange={(e) => setWarn({ ...warn, en: e.target.value })} />
                            <div className="flex justify-end gap-2">
                                <Button size="sm" variant="ghost" loading={busy} onClick={() => void save({ ai_warning: { en: '', ur: '' } })}>{t('rx.aiWarnReset')}</Button>
                                <Button size="sm" variant="primary" loading={busy} disabled={warn.en === ai.ai_warning.en && warn.ur === ai.ai_warning.ur} onClick={() => void save({ ai_warning: warn })} data-testid="rx-ai-warning-save">{t('rx.save')}</Button>
                            </div>
                        </div>
                    ) : null}
                    {ai.print_ai ? <SettingRow inline label={t('rx.aiNote2')} help={t('rx.aiNote2Hint')}><Switch checked={ai.ai_note.on} onChange={(v) => void save({ ai_note: { on: v, text: note } })} label={t('rx.aiNote2')} data-testid="rx-ai-note" /></SettingRow> : null}
                    {ai.print_ai && ai.ai_note.on ? (
                        <div className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:px-5">
                            <input aria-label={t('rx.aiNoteText')} dir="rtl" lang="ur" maxLength={200} value={note} onChange={(e) => setNote(e.target.value)} className={cn(controlClass, 'flex-1')} data-testid="rx-ai-note-text" />
                            <Button className="h-10" loading={busy} disabled={note === ai.ai_note.text} onClick={() => void save({ ai_note: { on: true, text: note } })}>{t('rx.save')}</Button>
                        </div>
                    ) : null}
                </SettingsGroup>
                ) : null}
                <SettingsGroup title={t('rx.moreTitle')} footer={t('rx.aiNote')}>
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
