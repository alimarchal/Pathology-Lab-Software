import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { BarChart3, CheckCircle2, ChevronDown, CloudOff, Sparkles } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Checkbox, Input, Select, Switch, useToast } from '@/components/ui';
import { FormAlert } from '@/components/form';
import { AiWarningBox } from '@/components/ai/parts';
import { ModelPicker, type PickedModel } from '@/components/ai/ModelPicker';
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
    ai_warning: AiWarningData;
}

/** ONE simple card: on/off, consent, recommended models, language, budget. Technical options are collapsed. Keys come from .env and are never shown. */
export default function AiSettings({ settings: s, terms, ai_warning }: Props) {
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
    const dirty = useMemo(
        () => enabled !== s.enabled || recommended !== s.use_recommended_models || language !== s.language || Number(budget) !== s.monthly_budget_usd || (accept && !s.consent.current) || showAdv,
        [enabled, recommended, language, budget, accept, s, showAdv],
    );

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
            if (showAdv) {
                body.advanced = {
                    providers: models.map((m) => (m.model.trim() === '' ? { provider: m.provider } : { provider: m.provider, model: m.model.trim() })),
                    ensemble_size: Number(ensemble),
                    rate_per_hour: Number(rate),
                    auto_on_entered: auto,
                    custom: { base_url: baseUrl.trim() === '' ? null : baseUrl.trim(), model: customModel.trim() === '' ? null : customModel.trim() },
                };
            }
            await api.put('/lab/ai/settings', body);
            toast.success(t('ai.settings.saved'));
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
        <AppLayout title={t('ai.settings.title')}>
            <div className="mx-auto flex max-w-3xl flex-col gap-5">
                <Card className="ai-panel p-0">
                    <div className="flex flex-wrap items-center gap-4 px-6 pt-6 pb-2">
                        <span className="grid size-11 shrink-0 place-items-center rounded-2xl bg-accent-soft text-accent"><Sparkles className="size-5" aria-hidden /></span>
                        <div className="min-w-0 flex-1">
                            <h2 className="text-[19px] font-semibold tracking-tight text-ink">{t('ai.settings.title')}</h2>
                            <p className="text-[13px] text-ink-3">{t('ai.settings.intro')}</p>
                        </div>
                        {statusBadge}
                    </div>

                    <div className="flex flex-col gap-6 px-6 py-5">
                        <FormAlert message={error} />
                        {!s.platform_enabled ? <p className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-ink" role="note" data-testid="ai-platform-off">{t('ai.settings.platformOffHint')}</p> : null}
                        {s.platform_enabled && unavailable ? (
                            <div className="flex items-start gap-3 rounded-xl bg-warning-soft px-4 py-3" role="status" data-testid="ai-settings-offline">
                                <CloudOff className="mt-0.5 size-5 shrink-0 text-warning" aria-hidden />
                                <div>
                                    <p className="text-[15px] font-semibold text-ink">{t('ai.unavailable')}</p>
                                    <p className="text-[13px] text-ink-2">{t('ai.unavailable.hintKey')}</p>
                                </div>
                            </div>
                        ) : null}

                        <div className="flex items-center justify-between gap-4">
                            <div>
                                <p className="text-[15px] font-medium text-ink" id="ai-on-label">{t('ai.settings.on')}</p>
                                <p className="text-[13px] text-ink-3">{t('ai.settings.onHint')}</p>
                            </div>
                            <Switch checked={enabled} onChange={setEnabled} label={t('ai.settings.on')} disabled={!s.platform_enabled} />
                        </div>

                        <div className="rounded-xl bg-surface-2/70 p-4 ring-1 ring-line">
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
                            <details className="mt-3">
                                <summary className="cursor-pointer text-[13px] font-medium text-accent">{t('ai.consent.read')}</summary>
                                <div className="mt-2 grid gap-4 text-[13px] text-ink-2 md:grid-cols-2">
                                    <LangText lang="en" text={terms.en} />
                                    <LangText lang="ur" text={terms.ur} />
                                </div>
                            </details>
                        </div>

                        <div className="flex flex-col gap-3">
                            <Checkbox label={t('ai.settings.recommended')} hint={t('ai.settings.recommendedHint')} checked={recommended} onChange={(e) => setRecommended(e.target.checked)} data-testid="ai-recommended" />
                            <div className="ms-7 flex flex-wrap gap-2" aria-label={t('ai.settings.models')}>
                                {s.advanced.available_providers.map((p) => (
                                    <Badge key={p.name} tone={p.configured ? 'success' : 'neutral'} dot>
                                        {p.label}: {p.configured ? t('ai.picker.keyEnv') : t('ai.picker.noKey')}
                                    </Badge>
                                ))}
                            </div>
                            <p className="ms-7 text-[12px] text-ink-3">{configured.length > 0 ? t('ai.settings.keysEnv') : t('ai.settings.keysNone')}</p>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <Select label={t('ai.settings.language')} hint={t('ai.settings.languageHint')} value={language} onChange={(e) => setLanguage(e.target.value as LanguageSetting)}
                                options={[{ value: 'both', label: t('ai.lang.bothFull') }, { value: 'en', label: 'English' }, { value: 'ur', label: 'اردو (Urdu)' }]} />
                            <Input label={t('ai.settings.budget')} hint={t('ai.settings.budgetHint')} type="number" min={1} step={1} inputMode="decimal" value={budget} onChange={(e) => setBudget(e.target.value)} error={fields.monthly_budget_usd} dir="ltr" />
                        </div>

                        <div>
                            <button type="button" onClick={() => setShowAdv((v) => !v)} aria-expanded={showAdv} aria-controls="ai-advanced" className="inline-flex items-center gap-1.5 text-[14px] font-medium text-ink-2 hover:text-ink" data-testid="ai-advanced-toggle">
                                <ChevronDown className={cn('size-4 transition', showAdv && 'rotate-180')} aria-hidden />
                                {t('ai.settings.advanced')}
                            </button>
                            {showAdv ? (
                                <div id="ai-advanced" className="mt-4 flex flex-col gap-4 rounded-xl p-4 ring-1 ring-line" data-testid="ai-advanced">
                                    <p className="text-[13px] text-ink-3">{t('ai.settings.advancedHint')}</p>
                                    <div className="flex flex-wrap items-center gap-3">
                                        <ModelPicker providers={s.advanced.available_providers} value={models} onChange={setModels} disabled={recommended} />
                                        {recommended ? <span className="text-[12px] text-ink-3">{t('ai.settings.pickerLocked')}</span> : null}
                                    </div>
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <Input label={t('ai.settings.ensemble')} type="number" min={1} max={3} value={ensemble} onChange={(e) => setEnsemble(e.target.value)} error={fields.ensemble_size} dir="ltr" />
                                        <Input label={t('ai.settings.rate')} hint={t('ai.settings.rateHint')} type="number" min={1} max={1000} value={rate} onChange={(e) => setRate(e.target.value)} error={fields.rate_per_hour} dir="ltr" />
                                        <Input label={t('ai.settings.customUrl')} hint={t('ai.settings.customUrlHint')} type="url" placeholder="https://" value={baseUrl} onChange={(e) => setBaseUrl(e.target.value)} error={fields['custom.base_url']} dir="ltr" />
                                        <Input label={t('ai.settings.customModel')} value={customModel} onChange={(e) => setCustomModel(e.target.value)} error={fields['custom.model']} dir="ltr" />
                                    </div>
                                    <div className="flex items-center justify-between gap-4">
                                        <div>
                                            <p className="text-[14px] font-medium text-ink">{t('ai.settings.auto')}</p>
                                            <p className="text-[12px] text-ink-3">{t('ai.settings.autoHint')}</p>
                                        </div>
                                        <Switch checked={auto} onChange={setAuto} label={t('ai.settings.auto')} />
                                    </div>
                                </div>
                            ) : null}
                        </div>

                        <AiWarningBox warning={ai_warning} />
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line px-6 py-4">
                        <Link href="/lab/ai/usage" className="inline-flex items-center gap-2 text-[14px] font-medium text-accent hover:underline"><BarChart3 className="size-4" aria-hidden />{t('ai.usage.title')}</Link>
                        <Button variant="primary" loading={busy} disabled={!dirty} onClick={() => void save()} data-testid="ai-save">{t('common.save')}</Button>
                    </div>
                </Card>
            </div>
        </AppLayout>
    );
}
