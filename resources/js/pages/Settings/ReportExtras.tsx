import SettingsLayout from '@/layouts/SettingsLayout';
import { Badge, Button, Checkbox, LinkButton, SettingRow, SelectBox, SettingsGroup, Switch, Textarea, controlClass } from '@/components/ui';
import { RowInput, SaveBar, useSettingsForm } from '@/components/settings/form';
import { useI18n } from '@/lib/i18n';

interface Props { previous_results: number; previous_graph: boolean; result_chart: boolean; print_ai?: boolean; ai_language?: string; ai_note?: { on: boolean; text: string }; ai_warning?: { en: string; ur: string }; ai_active?: boolean; range_bar: boolean; trend_chart: boolean; smart_page: boolean; feedback: { enabled: boolean; days: number }; glossary: { version: string; review_status: string; count: number } }
/** The names are the server's fields. The AI ones are sent only to people who were given the AI settings permission. */
interface Values {
    previous_results: number; previous_graph: boolean; result_chart: boolean; range_bar: boolean; trend_chart: boolean; smart_page: boolean; glossary_reviewed: boolean; feedback_enabled: boolean; feedback_days: string;
    print_ai: boolean; ai_language: string; ai_note: { on: boolean; text: string }; ai_warning: { en: string; ur: string };
}

const pick = (d: Props): Values => ({
    previous_results: d.previous_results, previous_graph: d.previous_graph, result_chart: d.result_chart, range_bar: d.range_bar, trend_chart: d.trend_chart, smart_page: d.smart_page, glossary_reviewed: false,
    feedback_enabled: d.feedback.enabled, feedback_days: String(d.feedback.days),
    print_ai: d.print_ai === true, ai_language: d.ai_language ?? 'both', ai_note: d.ai_note ?? { on: false, text: '' }, ai_warning: d.ai_warning ?? { en: '', ur: '' },
});

/** Settings > Report extras: earlier results beside today's (on by default) and optional features that stay off until a lab switches them on. */
export default function ReportExtras(props: Props) {
    const { t } = useI18n();
    const form = useSettingsForm<Values>('/settings/report-extras', pick(props), (d) => pick(d as unknown as Props), ({ feedback_days, ...rest }) => ({ ...rest, ...(feedback_days === undefined ? {} : { feedback_days: Number(feedback_days) }) }));
    const { values: v, set, errors } = form;
    const ai = props.ai_note !== undefined && props.ai_warning !== undefined;
    const toggle = (key: 'previous_graph' | 'result_chart' | 'range_bar' | 'trend_chart' | 'smart_page' | 'print_ai', label: string, help: string, testId: string) => (
        <SettingRow id={key} inline label={label} help={help}><Switch checked={v[key]} onChange={(on) => { set(key, on); if (key === 'smart_page') set('glossary_reviewed', false); }} label={label} data-testid={testId} /></SettingRow>
    );

    return (
        <SettingsLayout title={t('rx.title')} narrow>
            <div className="flex flex-col gap-6" data-testid="report-extras">
                <SettingsGroup title={t('rx.prevTitle')} footer={t('rx.prevNote')}>
                    <SettingRow id="previous_results" label={t('rx.prev')} help={t('rx.prevHint')}>
                        <SelectBox aria-label={t('rx.prev')} className={controlClass} value={String(v.previous_results)} onChange={(e) => set('previous_results', Number(e.target.value))} data-testid="rx-prev">
                            <option value="2">{t('rx.prev2')}</option>
                            <option value="1">{t('rx.prev1')}</option>
                            <option value="0">{t('rx.prev0')}</option>
                        </SelectBox>
                    </SettingRow>
                    {v.previous_results > 0 ? toggle('previous_graph', t('rx.graph'), t('rx.graphHint'), 'rx-graph') : null}
                    {toggle('result_chart', t('rx.chart'), t('rx.chartHint'), 'rx-chart')}
                </SettingsGroup>
                <SettingsGroup title={t('rx.moreTitle')}>
                    {toggle('range_bar', t('rx.bar'), t('rx.barHint'), 'rx-bar')}
                    {toggle('trend_chart', t('rx.trend'), t('rx.trendHint'), 'rx-trend')}
                    {toggle('smart_page', t('rx.smart'), t('rx.smartHint'), 'rx-smart')}
                    {v.smart_page && !props.smart_page ? (
                        <div className="flex flex-col gap-2 px-4 py-3 sm:px-5">
                            <p className="flex flex-wrap items-center gap-2 text-[12.5px] text-ink-3"><Badge tone="warning">{t('rx.draft')}</Badge>{t('rx.glossary', { n: props.glossary.count, v: props.glossary.version })}</p>
                            <Checkbox label={t('rx.reviewed')} checked={v.glossary_reviewed} onChange={(e) => set('glossary_reviewed', e.target.checked)} error={errors.glossary_reviewed} data-testid="rx-reviewed" />
                        </div>
                    ) : null}
                    <SettingRow id="feedback" inline label={t('rx.feedback')} help={t('rx.feedbackHint')}><Switch checked={v.feedback_enabled} onChange={(on) => set('feedback_enabled', on)} label={t('rx.feedback')} data-testid="rx-feedback" /></SettingRow>
                    {v.feedback_enabled ? (
                        <SettingRow label={t('rx.days')} error={errors.feedback_days}><RowInput label={t('rx.days')} type="number" inputMode="numeric" value={v.feedback_days} onChange={(x) => set('feedback_days', x)} invalid={Boolean(errors.feedback_days)} /></SettingRow>
                    ) : null}
                </SettingsGroup>
                {ai ? (
                    <SettingsGroup title={t('rx.aiTitle')} footer={props.ai_active ? undefined : t('rx.aiOff')} actions={<LinkButton size="sm" href="/lab/ai/settings">{t('rx.aiSetup')}</LinkButton>}>
                        {toggle('print_ai', t('rx.ai'), t('rx.aiHint'), 'rx-ai')}
                        {v.print_ai ? (
                            <>
                                <SettingRow id="ai_language" label={t('rx.aiLang')} help={t('rx.aiLangHint')}>
                                    <SelectBox aria-label={t('rx.aiLang')} className={controlClass} value={v.ai_language} onChange={(e) => set('ai_language', e.target.value)} data-testid="rx-ai-lang">
                                        <option value="both">{t('rx.aiLang.both')}</option>
                                        <option value="ur">{t('rx.aiLang.ur')}</option>
                                        <option value="en">{t('rx.aiLang.en')}</option>
                                    </SelectBox>
                                </SettingRow>
                                <div data-testid="rx-ai-warning">
                                    <SettingRow id="ai_warning" stacked label={t('rx.aiWarn')} help={t('rx.aiWarnHint')} error={errors['ai_warning.en'] ?? errors['ai_warning.ur']}>
                                        <div className="flex flex-col gap-3">
                                            <Textarea label={t('rx.aiWarnUr')} dir="rtl" lang="ur" rows={3} maxLength={300} value={v.ai_warning.ur} onChange={(e) => set('ai_warning', { ...v.ai_warning, ur: e.target.value })} />
                                            <Textarea label={t('rx.aiWarnEn')} dir="ltr" lang="en" rows={2} maxLength={300} value={v.ai_warning.en} onChange={(e) => set('ai_warning', { ...v.ai_warning, en: e.target.value })} />
                                            <div><Button size="sm" onClick={() => set('ai_warning', { en: '', ur: '' })}>{t('rx.aiWarnReset')}</Button></div>
                                        </div>
                                    </SettingRow>
                                </div>
                                <SettingRow inline label={t('rx.aiNote2')} help={t('rx.aiNote2Hint')}><Switch checked={v.ai_note.on} onChange={(on) => set('ai_note', { ...v.ai_note, on })} label={t('rx.aiNote2')} data-testid="rx-ai-note" /></SettingRow>
                                {v.ai_note.on ? (
                                    <SettingRow stacked label={t('rx.aiNoteText')} error={errors['ai_note.text']}>
                                        <input aria-label={t('rx.aiNoteText')} dir="rtl" lang="ur" maxLength={200} value={v.ai_note.text} onChange={(e) => set('ai_note', { ...v.ai_note, text: e.target.value })} className={controlClass} data-testid="rx-ai-note-text" />
                                    </SettingRow>
                                ) : null}
                            </>
                        ) : null}
                    </SettingsGroup>
                ) : null}
            </div>
            <SaveBar form={form} testId="rx-save" />
        </SettingsLayout>
    );
}
