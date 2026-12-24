import { useMemo, useState, type ReactNode } from 'react';
import { AlertTriangle, Check, ChevronDown, Info, Lightbulb, Pencil, Printer, RotateCcw, Sparkles, Stethoscope, X } from 'lucide-react';
import { Badge, Button, Switch, Tabs, useToast } from '@/components/ui';
import { PrintLanguage } from '@/components/ai/PrintLanguage';
import { AiWarningBox, ConfidenceBadge, PairText, ReviewStatus, SectionTitle, UrgencyBadge, type LangView } from '@/components/ai/parts';
import { PatientSummary } from '@/components/ai/PatientSummary';
import { ReviewSheet, type ReviewMode } from '@/components/ai/ReviewSheet';
import { LangText } from '@/lib/ai/text';
import type { AiAnalysis, AiFinding, AiWarningData, Lang, Pair } from '@/lib/ai/types';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import { aiErrorText } from '@/lib/ai/errors';

interface Props {
    analysis: AiAnalysis;
    warning?: AiWarningData | null;
    languages: ReadonlyArray<Lang>;
    canReview: boolean;
    canRequest: boolean;
    /** the lab's setting, used until this report has its own choice */
    printLanguage?: string;
    /** Replace the analysis after a decision / print toggle. */
    onChange: (a: AiAnalysis) => void;
    /** "Analyse again" after a rejection or a failure. */
    onAgain?: () => void;
}

const OFFLINE = /connection|timed out|could not be reached|no api key|http 5\d\d/i;

/** True when a failed analysis failed because no model could be reached (offline / no key), not because the model answered badly. */
export function failedBecauseOffline(a: AiAnalysis): boolean {
    const texts = [a.error ?? '', ...(a.runs ?? []).map((r) => r.error ?? '')];
    return texts.some((x) => OFFLINE.test(x));
}

function isUrduFor(languages: ReadonlyArray<Lang>, a: AiAnalysis): boolean {
    return languages.includes('ur') && a.urdu?.hidden !== true;
}

/** The AI result card: fixed warning, 3-5 line note (EN/UR), confidence with reasons and model agreement, findings, doubt, follow-up, doctor actions. */
export function AnalysisCard({ analysis: a, warning, languages, canReview, canRequest, printLanguage = 'both', onChange, onAgain }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const urdu = isUrduFor(languages, a);
    const english = languages.includes('en') || !urdu;
    const [view, setView] = useState<LangView>(english && urdu ? 'both' : urdu ? 'ur' : 'en');
    const [mode, setMode] = useState<ReviewMode | null>(null);
    const [printBusy, setPrintBusy] = useState(false);
    const [more, setMore] = useState(false);

    if (a.status === 'failed') return <FailedCard a={a} warning={warning} canRequest={canRequest} onAgain={onAgain} />;

    const note: Pair = a.doctor_note ?? a.summary ?? { en: '', ur: null };
    const accepted = a.review_decision === 'accepted' || a.review_decision === 'edited';
    const showText = a.review?.text_en && accepted;
    const togglePrint = async (on: boolean) => {
        setPrintBusy(true);
        try {
            const r = await api.post<{ data: { analysis: AiAnalysis } }>(`/lab/ai/analyses/${a.id}/print`, { print: on });
            onChange(r.data.analysis);
            toast.success(t(on ? 'ai.print.on' : 'ai.print.off'));
        } catch (e) {
            toast.error(aiErrorText(e, t));
        } finally {
            setPrintBusy(false);
        }
    };

    return (
        <article className="flex flex-col gap-5" data-testid="ai-card" aria-label={t('ai.card.label')}>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <ReviewStatus a={a} />
                {english && urdu ? (
                    <Tabs<LangView> items={[{ key: 'both', label: t('ai.lang.both') }, { key: 'en', label: 'English' }, { key: 'ur', label: 'اردو' }]} value={view} onChange={setView} />
                ) : null}
            </div>

            <AiWarningBox warning={warning} languages={languages} />

            {a.urdu?.hidden ? (
                <p className="flex items-start gap-2 rounded-lg bg-active px-3 py-2 text-[13px] text-ink-2" data-testid="ai-urdu-hidden">
                    <Info className="mt-0.5 size-4 shrink-0" aria-hidden />
                    {t('ai.urduHidden')}
                </p>
            ) : null}

            <section aria-labelledby={`note-${a.id}`}>
                <SectionTitle icon={<Sparkles className="size-3.5" aria-hidden />}><span id={`note-${a.id}`}>{t('ai.note')}</span></SectionTitle>
                <PairText pair={note} view={view} urduHidden={a.urdu?.hidden} className="text-[15px] leading-relaxed text-ink" />
                {showText ? (
                    <div className="mt-4 rounded-xl bg-success-soft p-4" data-testid="ai-accepted-text">
                        <p className="mb-1 text-[12px] font-semibold text-success">{t('ai.acceptedText')}</p>
                        <PairText pair={{ en: a.review?.text_en ?? '', ur: a.review?.text_ur ?? null }} view={view} className="text-[14px] text-ink" />
                    </div>
                ) : null}
            </section>

            <ConfidenceBlock a={a} />

            {a.urgency_text ? (
                <section aria-label={t('ai.urgency.title')} className="flex flex-wrap items-start gap-3">
                    <UrgencyBadge urgency={a.urgency} />
                    <div className="min-w-0 flex-1"><PairText pair={{ en: a.urgency_text.en, ur: a.urgency_text.ur }} view={view} urduHidden={a.urdu?.hidden} className="text-[14px] text-ink-2" /></div>
                </section>
            ) : null}

            {(a.findings ?? []).length > 0 ? (
                <section aria-label={t('ai.findings')}>
                    <SectionTitle icon={<Stethoscope className="size-3.5" aria-hidden />}>{t('ai.findings')}</SectionTitle>
                    <ul className="divide-y divide-line rounded-xl bg-surface-2/60 ring-1 ring-line">
                        {(a.findings ?? []).map((f) => <FindingRow key={f.id} f={f} view={view} urduHidden={a.urdu?.hidden} />)}
                    </ul>
                </section>
            ) : null}

            <div className="grid gap-5 lg:grid-cols-2">
                <ListBlock title={t('ai.alsoConsider')} icon={<Lightbulb className="size-3.5" aria-hidden />} items={a.also_consider ?? []} view={view} urduHidden={a.urdu?.hidden} testId="ai-also-consider" />
                <ListBlock title={t('ai.couldBeWrong')} icon={<AlertTriangle className="size-3.5" aria-hidden />} items={a.could_be_wrong ?? []} view={view} urduHidden={a.urdu?.hidden} testId="ai-could-be-wrong" tone="warn" />
            </div>

            {(a.followup_tests ?? []).length > 0 ? (
                <section aria-label={t('ai.followup')}>
                    <SectionTitle>{t('ai.followup')}</SectionTitle>
                    <ul className="flex flex-col gap-2">
                        {(a.followup_tests ?? []).map((f) => (
                            <li key={f.code} className="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-[14px]">
                                <Badge tone="accent"><span className="ltr-iso">{f.code}</span></Badge>
                                <span className="font-medium text-ink">{f.name}</span>
                                {f.reason_en ? <span className="min-w-0 text-ink-2">{view !== 'ur' || !f.reason_ur || a.urdu?.hidden ? f.reason_en : null}{view !== 'en' && f.reason_ur && !a.urdu?.hidden ? <LangText lang="ur" text={f.reason_ur} className="mt-1" /> : null}</span> : null}
                            </li>
                        ))}
                    </ul>
                </section>
            ) : null}

            <div className="flex flex-wrap items-center gap-3 border-t border-line pt-4" data-testid="ai-actions">
                {a.review_decision === null ? (
                    canReview ? (
                        <>
                            <Button variant="primary" icon={<Check className="size-4" aria-hidden />} onClick={() => setMode('accept')} data-testid="ai-accept">{t('ai.accept')}</Button>
                            <Button icon={<Pencil className="size-4" aria-hidden />} onClick={() => setMode('edit')} data-testid="ai-edit">{t('ai.edit')}</Button>
                            <Button variant="ghost" className="text-danger" icon={<X className="size-4" aria-hidden />} onClick={() => setMode('reject')} data-testid="ai-reject">{t('ai.reject')}</Button>
                            <span className="text-[13px] text-ink-3">{t('ai.actionsHint')}</span>
                        </>
                    ) : (
                        <span className="text-[13px] text-ink-3">{t('ai.waitingReview')}</span>
                    )
                ) : accepted ? (
                    <>
                        <p className="text-[13px] text-ink-2" data-testid="ai-reviewed-by">
                            {t('ai.reviewedBy', { name: a.review?.by ?? '-', date: a.review?.at ? formatDate(a.review.at, true) : '' })}
                        </p>
                        {canReview && a.printed_on_report ? <PrintLanguage analysisId={a.id} value={a.print_language ?? printLanguage} onSaved={onChange} className="ms-auto h-9 w-44" /> : null}
                        {canReview ? (
                            <label className={cn('inline-flex items-center gap-2 text-[14px] font-medium text-ink', !a.printed_on_report && 'ms-auto')}>
                                <Printer className="size-4 text-ink-3" aria-hidden />
                                {t('ai.printOnReport')}
                                <Switch checked={a.printed_on_report} onChange={(v) => void togglePrint(v)} label={t('ai.printOnReport')} disabled={printBusy} />
                            </label>
                        ) : a.printed_on_report ? <Badge tone="success">{t('ai.printsOnReport')}</Badge> : null}
                    </>
                ) : (
                    <>
                        <p className="text-[13px] text-ink-2">{t('ai.rejectedNote', { name: a.review?.by ?? '-' })}</p>
                        {canRequest && onAgain ? <Button icon={<RotateCcw className="size-4" aria-hidden />} onClick={onAgain} data-testid="ai-again">{t('ai.analyseAgain')}</Button> : null}
                    </>
                )}
            </div>

            <PatientSummary analysis={a} languages={languages} canReview={canReview} onChange={onChange} />

            <div>
                <button type="button" onClick={() => setMore((m) => !m)} aria-expanded={more} className="inline-flex items-center gap-1.5 text-[13px] font-medium text-ink-2 hover:text-ink">
                    <ChevronDown className={cn('size-4 transition', more && 'rotate-180')} aria-hidden />
                    {t('ai.details')}
                </button>
                {more ? <Details a={a} /> : null}
            </div>

            <ReviewSheet mode={mode} analysis={a} onClose={() => setMode(null)} onDone={(next) => { setMode(null); onChange(next); }} />
        </article>
    );
}

function ConfidenceBlock({ a }: { a: AiAnalysis }) {
    const { t } = useI18n();
    const c = a.confidence;
    const b = a.confidence_breakdown ?? {};
    const reasons = useMemo(() => {
        const r: string[] = [];
        if (b.models_ok !== undefined) r.push(t('ai.why.models', { n: b.models_ok }));
        if (b.single_model) r.push(t('ai.why.single'));
        else if (b.models_disagree) r.push(t('ai.why.disagree'));
        else if (b.models_ok !== undefined && b.models_ok > 1) r.push(t('ai.why.agree'));
        if ((b.rule_disagreements ?? 0) > 0) r.push(t('ai.why.contradict', { n: b.rule_disagreements ?? 0 }));
        else r.push(t('ai.why.rulesOk'));
        if ((b.missed_flags ?? []).length > 0) r.push(t('ai.why.missed', { n: (b.missed_flags ?? []).length }));
        if ((b.patterns_fired ?? []).length > 0) r.push(t('ai.why.patterns', { n: (b.patterns_fired ?? []).length }));
        return r;
    }, [b, t]);
    if (!c) return null;
    return (
        <section aria-label={t('ai.confidence')} className="rounded-xl bg-surface-2/60 p-4 ring-1 ring-line" data-testid="ai-confidence">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span className="text-[13px] font-semibold text-ink-2">{t('ai.confidence')}</span>
                <ConfidenceBadge label={c.label} percent={c.percent} />
                <span className="text-[13px] text-ink-2">
                    {t('ai.models')}: {(a.providers ?? []).map((p) => p.provider).join(', ') || '-'}
                </span>
                {c.models_disagree ? (
                    <Badge tone="warning"><AlertTriangle className="size-3.5" aria-hidden />{t('ai.modelsDisagree')}</Badge>
                ) : null}
            </div>
            <ul className="mt-3 flex flex-col gap-1 text-[13px] text-ink-2">
                {reasons.map((r) => <li key={r} className="flex gap-2"><span className="text-ink-3" aria-hidden>•</span><span>{r}</span></li>)}
            </ul>
        </section>
    );
}

function FindingRow({ f, view, urduHidden }: { f: AiFinding; view: LangView; urduHidden?: boolean }) {
    const { t } = useI18n();
    const rule = f.rule_check === 'agrees' ? t('ai.rule.agrees') : f.rule_check === 'disagrees' ? t('ai.rule.disagrees') : t('ai.rule.neutral');
    return (
        <li className="flex flex-col gap-1.5 px-4 py-3" data-testid="ai-finding">
            <div className="flex flex-wrap items-center gap-2">
                {f.parameter_code ? <span className="ltr-iso rounded-md bg-active px-2 py-0.5 font-mono text-[12px] font-semibold text-ink">{f.parameter_code}</span> : null}
                <Badge tone={f.direction.includes('critical') ? 'danger' : f.direction === 'normal' ? 'success' : 'warning'}>{t(`ai.dir.${f.direction}` as 'ai.dir.low')}</Badge>
                <ConfidenceBadge label={f.confidence.label} percent={f.confidence.percent} />
                {f.urgency !== 'routine' ? <UrgencyBadge urgency={f.urgency} /> : null}
            </div>
            <PairText pair={f.text} view={view} urduHidden={urduHidden} className="text-[14px] text-ink" />
            <p className="text-[12px] text-ink-3">
                {t('ai.agreement', { a: f.agreement.models_agreeing, b: f.agreement.models_total })} · {rule}
                {f.evidence ? <> · <span className="ltr-iso">{f.evidence}</span></> : null}
            </p>
        </li>
    );
}

function ListBlock({ title, icon, items, view, urduHidden, testId, tone }: { title: string; icon: ReactNode; items: Pair[]; view: LangView; urduHidden?: boolean; testId: string; tone?: 'warn' }) {
    return (
        <section aria-label={title} data-testid={testId} className={cn('rounded-xl p-4 ring-1', tone === 'warn' ? 'bg-warning-soft ring-warning/25' : 'bg-surface-2/60 ring-line')}>
            <SectionTitle icon={icon}>{title}</SectionTitle>
            <ul className="flex flex-col gap-2.5">
                {items.map((p, i) => (
                    <li key={i} className="flex gap-2 text-[14px] text-ink">
                        <span className="mt-2 size-1.5 shrink-0 rounded-full bg-ink-3" aria-hidden />
                        <div className="min-w-0 flex-1"><PairText pair={p} view={view} urduHidden={urduHidden} /></div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Details({ a }: { a: AiAnalysis }) {
    const { t } = useI18n();
    const u = a.usage;
    return (
        <dl className="mt-3 grid gap-x-8 gap-y-2 text-[13px] sm:grid-cols-2" data-testid="ai-details">
            <Row k={t('ai.det.formula')} v={<span className="ltr-iso">{a.confidence_breakdown?.formula ?? '0.45 agreement + 0.40 rules + 0.15 stated'}</span>} />
            <Row k={t('ai.det.models')} v={(a.providers ?? []).map((p) => `${p.provider} (${p.model})`).join(', ') || '-'} />
            <Row k={t('ai.det.prompt')} v={<span className="ltr-iso">{a.source === 'auto' ? `${t('ai.det.auto')}` : t('ai.det.manual')}</span>} />
            {u ? <Row k={t('ai.det.tokens')} v={<span className="ltr-iso">{u.tokens_in} / {u.tokens_out}</span>} /> : null}
            {u ? <Row k={t('ai.det.cost')} v={<span className="ltr-iso">${u.cost_estimate.toFixed(4)}</span>} /> : null}
            <Row k={t('ai.det.created')} v={formatDate(a.created_at, true)} />
        </dl>
    );
}

function Row({ k, v }: { k: string; v: ReactNode }) {
    return (
        <div className="flex gap-2">
            <dt className="shrink-0 text-ink-3">{k}</dt>
            <dd className="min-w-0 text-ink">{v}</dd>
        </div>
    );
}

function FailedCard({ a, warning, canRequest, onAgain }: { a: AiAnalysis; warning?: AiWarningData | null; canRequest: boolean; onAgain?: () => void }) {
    const { t } = useI18n();
    const offline = failedBecauseOffline(a);
    return (
        <div className="flex flex-col gap-4" data-testid="ai-failed" role="alert">
            <div className="flex items-start gap-3 rounded-xl bg-danger-soft p-4">
                <AlertTriangle className="mt-0.5 size-5 shrink-0 text-danger" aria-hidden />
                <div className="min-w-0">
                    <p className="text-[15px] font-semibold text-danger">{offline ? t('ai.unavailable') : t('ai.failed.title')}</p>
                    <p className="mt-0.5 text-[13px] text-ink-2">{offline ? t('ai.unavailable.hintRun') : t('ai.failed.hint')}</p>
                </div>
            </div>
            <AiWarningBox warning={warning} />
            {canRequest && onAgain ? <div><Button icon={<RotateCcw className="size-4" aria-hidden />} onClick={onAgain} data-testid="ai-retry">{t('ai.retry')}</Button></div> : null}
        </div>
    );
}

