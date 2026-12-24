import { useState } from 'react';
import { router } from '@inertiajs/react';
import { BarChart3, CheckCircle2, ChevronDown, CloudOff } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Badge, Checkbox, LinkButton, SettingRow, SettingsGroup, Switch, useToast, SelectBox } from '@/components/ui';
import { controlClass } from '@/components/ui/Field';
import { AiWarningBox } from '@/components/ai/parts';
import { ModelPicker, type PickedModel } from '@/components/ai/ModelPicker';
import { SaveBar } from '@/components/settings/form';
import { aiErrorText } from '@/lib/ai/errors';
import { LangText } from '@/lib/ai/text';
import type { AiSettingsView, AiWarningData, LanguageSetting } from '@/lib/ai/types';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

interface Props {
    settings: AiSettingsView;
    terms: { version: string; en: string; ur: string };
    can_auto: boolean;
    ai_warning: AiWarningData;
}

/** On/off, consent, language, budget and recommended models as plain rows. Technical options are collapsed. Keys come from .env and are never shown. */
export default function AiSettings(props: Props) {
    const [round, setRound] = useState(0);
    return <AiForm key={round} {...props} onUndo={() => setRound((n) => n + 1)} />;
}

function AiForm({ settings: s, terms, can_auto, ai_warning, onUndo }: Props & { onUndo: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [enabled, setEnabled] = useState(s.enabled);
    const [accept, setAccept] = useState(s.consent.current);
    const [recommended, setRecommended] = useState(s.use_recommended_models);
    const [language, setLanguage] = useState<LanguageSetting>(s.language);
    const [budget, setBudget] = useState(String(s.monthly_budget_usd));
    const [showAdv, setShowAdv] = useState(false);
    const [models, setModels] = useState<PickedModel[]>(s.advanced.providers.map((p) => ({ provider: p.provider, model: p.model ?? '' })));
    const [ensemble, setEnsemble] = useState(String(s.advanced.ensemble_size));
    const [rate, setRate] = useState(String(s.advanced.rate_per_hour));
    const [auto, setAuto] = useState(s.advanced.auto_on_entered);
    const [baseUrl, setBaseUrl] = useState(s.advanced.custom.base_url ?? '');
    const [customModel, setCustomModel] = useState(s.advanced.custom.model ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fields, setFields] = useState<Record<string, string>>({});

    const configured = s.advanced.available_providers.filter((p) => p.configured);
    const unavailable = s.effective_models.length === 0;
    const advanced = JSON.stringify(models) !== JSON.stringify(s.advanced.providers.map((p) => ({ provider: p.provider, model: p.model ?? '' })))
        || Number(ensemble) !== s.advanced.ensemble_size || Number(rate) !== s.advanced.rate_per_hour || baseUrl !== (s.advanced.custom.base_url ?? '') || customModel !== (s.advanced.custom.model ?? '');
    const dirty = enabled !== s.enabled || recommended !== s.use_recommended_models || language !== s.language || Number(budget) !== s.monthly_budget_usd || (accept && !s.consent.current) || advanced || auto !== s.advanced.auto_on_entered;

    const save = async () => {
        setError(null);
        setFields({});
        if (enabled && !accept && !s.consent.current) {
            setFields({ consent: t('ai.consent.required') });
            return;
        }
        setBusy(true);
        try {
            if (accept && !s.consent.current) await api.post('/lab/ai/settings/consent', { accept: true });
            const body: Record<string, unknown> = { enabled, use_recommended_models: recommended, language };
            if (budget.trim() !== '') body.monthly_budget_usd = Number(budget);
            if (advanced) {
                body.advanced = {
                    providers: models.map((m) => (m.model.trim() === '' ? { provider: m.provider } : { provider: m.provider, model: m.model.trim() })),
                    ensemble_size: Number(ensemble),
                    rate_per_hour: Number(rate),
                    custom: { base_url: baseUrl.trim() === '' ? null : baseUrl.trim(), model: customModel.trim() === '' ? null : customModel.trim() },
                };
            }
            if (can_auto && auto !== s.advanced.auto_on_entered) body.advanced = { ...(body.advanced as object | undefined), auto_on_entered: auto };
            await api.put('/lab/ai/settings', body);
            toast.success(t('st.saved'));
            router.reload({ only: ['settings', 'nav'] });
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) {
                const f = e.firstErrors;
                if (Object.keys(f).length > 0) setFields(Object.fromEntries(Object.entries(f).map(([k, v]) => [k.replace(/^advanced\./, ''), v])));
            }
            setError(aiErrorText(e, t));
        } finally {
            setBusy(false);
        }
    };

    const statusBadge = s.active ? <Badge tone="success" dot>{t('ai.settings.active')}</Badge> : <Badge tone="neutral">{t(s.platform_enabled ? 'ai.settings.inactive' : 'ai.settings.platformOff')}</Badge>;

    return (
        <SettingsLayout
            title={t('ai.settings.title')}
            narrow
            actions={(
                <>
                    {statusBadge}
                    <LinkButton href="/lab/ai/usage" icon={<BarChart3 className="size-4" aria-hidden />}>{t('ai.usage.title')}</LinkButton>
                </>
            )}
        >
            <div className="flex flex-col gap-6">
                {!s.platform_enabled ? <p className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-ink" role="note" data-testid="ai-platform-off">{t('ai.settings.platformOffHint')}</p> : null}
                {s.platform_enabled && unavailable ? (
                    <div className="flex items-start gap-3 rounded-xl bg-warning-soft px-4 py-3" role="status" data-testid="ai-settings-offline">
                        <CloudOff className="mt-0.5 size-5 shrink-0 text-warning" aria-hidden />
                        <div>
                            <p className="text-[14px] font-semibold text-ink">{t('ai.unavailable')}</p>
                            <p className="text-[13px] text-ink-2">{t('ai.unavailable.hintKey')}</p>
                        </div>
                    </div>
                ) : null}

                <SettingsGroup>
                    <SettingRow id="enabled" inline label={t('ai.settings.on')} help={t('ai.settings.onHint')}>
                        <Switch checked={enabled} onChange={setEnabled} label={t('ai.settings.on')} disabled={!s.platform_enabled} />
                    </SettingRow>
                    <div className="px-4 py-3 sm:px-5">
                        {s.consent.current ? (
                            <p className="flex items-center gap-2 text-[14px] text-success" data-testid="ai-consent-ok">
                                <CheckCircle2 className="size-4 shrink-0" aria-hidden />
                                {t('ai.consent.accepted', { date: s.consent.accepted_at ? formatDate(s.consent.accepted_at, true) : '', v: s.consent.terms_version ?? '' })}
                            </p>
                        ) : (
                            <>
                                <Checkbox label={t('ai.consent.tick')} checked={accept} onChange={(e) => setAccept(e.target.checked)} error={fields.consent} data-testid="ai-consent" />
                                {s.consent.accepted_at ? <p className="mt-1 ms-7 text-[12px] text-warning">{t('ai.consent.newVersion')}</p> : null}
                            </>
                        )}
                        <details className="mt-2">
                            <summary className="cursor-pointer text-[13px] font-medium text-accent">{t('ai.consent.read')}</summary>
                            <div className="mt-2 grid gap-4 text-[13px] text-ink-2 md:grid-cols-2">
                                <LangText lang="en" text={terms.en} />
                                <LangText lang="ur" text={terms.ur} />
                            </div>
                        </details>
                    </div>
                    {can_auto ? (
                        <SettingRow inline label={t('ai.settings.auto')} help={t('ai.settings.autoHint')}>
                            <Switch checked={auto} onChange={setAuto} label={t('ai.settings.auto')} data-testid="ai-auto" />
                        </SettingRow>
                    ) : null}
                    <SettingRow id="language" label={t('ai.settings.language')} help={t('ai.settings.languageHint')}>
                        <SelectBox className={controlClass} aria-label={t('ai.settings.language')} value={language} onChange={(e) => setLanguage(e.target.value as LanguageSetting)}>
                            <option value="both">{t('ai.lang.bothFull')}</option>
                            <option value="en">English</option>
                            <option value="ur">اردو (Urdu)</option>
                        </SelectBox>
                    </SettingRow>
                    <SettingRow id="budget" label={t('ai.settings.budget')} help={t('ai.settings.budgetHint')} error={fields.monthly_budget_usd}>
                        <input className={controlClass} aria-label={t('ai.settings.budget')} type="number" min={1} step={1} inputMode="decimal" value={budget} onChange={(e) => setBudget(e.target.value)} dir="ltr" />
                    </SettingRow>
                    <div id="models" className="flex flex-col gap-2.5 px-4 py-3 sm:px-5">
                        <Checkbox label={t('ai.settings.recommended')} hint={t('ai.settings.recommendedHint')} checked={recommended} onChange={(e) => setRecommended(e.target.checked)} data-testid="ai-recommended" />
                        <div className="ms-7 flex flex-wrap gap-2" aria-label={t('ai.settings.models')}>
                            {s.advanced.available_providers.map((p) => (
                                <Badge key={p.name} tone={p.configured ? 'success' : 'neutral'} dot>
                                    {p.label}: {p.configured ? t('ai.picker.keyEnv') : t('ai.picker.noKey')}
                                </Badge>
                            ))}
                        </div>
                        {configured.length === 0 ? <p className="ms-7 text-[12px] text-ink-3">{t('ai.settings.keysNone')}</p> : null}
                    </div>
                </SettingsGroup>

                <div>
                    <button type="button" onClick={() => setShowAdv((v) => !v)} aria-expanded={showAdv} aria-controls="ai-advanced" className="inline-flex items-center gap-1.5 px-1 text-[14px] font-medium text-ink-2 hover:text-ink" data-testid="ai-advanced-toggle">
                        <ChevronDown className={cn('size-4 transition', showAdv && 'rotate-180')} aria-hidden />
                        {t('ai.settings.advanced')}
                    </button>
                    {showAdv ? (
                        <div id="ai-advanced" className="mt-3" data-testid="ai-advanced">
                            <SettingsGroup>
                                <SettingRow label={t('ai.settings.models')} help={recommended ? t('ai.settings.pickerLocked') : undefined}>
                                    <ModelPicker providers={s.advanced.available_providers} value={models} onChange={setModels} disabled={recommended} />
                                </SettingRow>
                                <SettingRow label={t('ai.settings.ensemble')} error={fields.ensemble_size}>
                                    <input className={controlClass} aria-label={t('ai.settings.ensemble')} type="number" min={1} max={3} value={ensemble} onChange={(e) => setEnsemble(e.target.value)} dir="ltr" />
                                </SettingRow>
                                <SettingRow label={t('ai.settings.rate')} help={t('ai.settings.rateHint')} error={fields.rate_per_hour}>
                                    <input className={controlClass} aria-label={t('ai.settings.rate')} type="number" min={1} max={1000} value={rate} onChange={(e) => setRate(e.target.value)} dir="ltr" />
                                </SettingRow>
                                <SettingRow label={t('ai.settings.customUrl')} help={t('ai.settings.customUrlHint')} error={fields['custom.base_url']}>
                                    <input className={controlClass} aria-label={t('ai.settings.customUrl')} type="url" placeholder="https://" value={baseUrl} onChange={(e) => setBaseUrl(e.target.value)} dir="ltr" />
                                </SettingRow>
                                <SettingRow label={t('ai.settings.customModel')} error={fields['custom.model']}>
                                    <input className={controlClass} aria-label={t('ai.settings.customModel')} value={customModel} onChange={(e) => setCustomModel(e.target.value)} dir="ltr" />
                                </SettingRow>
                            </SettingsGroup>
                        </div>
                    ) : null}
                </div>

                <AiWarningBox warning={ai_warning} />
                <SaveBar testId="ai-save" form={{ dirty, busy, save, error, undo: onUndo }} />
            </div>
        </SettingsLayout>
    );
}
