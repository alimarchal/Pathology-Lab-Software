import { useEffect, type ReactNode } from 'react';
import { ensureUrduFont } from '@/lib/urduFont';
import { CheckCircle2, ShieldAlert, Sparkles, XCircle, Pencil } from 'lucide-react';
import { Badge, type Tone } from '@/components/ui';
import { LangText } from '@/lib/ai/text';
import { FIXED_WARNING, type AiAnalysis, type AiWarningData, type ConfidenceLabel, type Lang, type Pair, type ReviewDecision, type Urgency } from '@/lib/ai/types';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

/**
 * The fixed bilingual warning. There is deliberately no close button, no prop to hide it and no setting: it is part of every AI surface (addendum 17b).
 * The server copy is used when present (same constant), the compiled copy otherwise.
 */
/** The fixed warning, always shown: in both languages, or over the full width in the one language the lab uses for AI text. */
export function AiWarningBox({ warning, className, languages }: { warning?: AiWarningData | null; className?: string; languages?: ReadonlyArray<Lang> }) {
    const { t } = useI18n();
    const w = warning ?? FIXED_WARNING;
    const one = languages?.length === 1 ? languages[0] : null;
    return (
        <div role="note" aria-label={t('ai.warning.label')} data-testid="ai-warning" className={cn('rounded-xl border border-warning/30 bg-warning-soft p-4', className)}>
            <div className="flex items-start gap-3">
                <ShieldAlert className="mt-0.5 size-5 shrink-0 text-warning" aria-hidden />
                <div dir="ltr" className={cn('grid min-w-0 flex-1 gap-3 md:gap-6', !one && 'md:grid-cols-2')}>
                    {one !== 'ur' ? <LangText lang="en" text={w.en} className="text-[14px] leading-snug font-medium text-ink" /> : null}
                    {one !== 'en' ? <LangText lang="ur" text={w.ur} className="text-[15px] font-medium text-ink" /> : null}
                </div>
            </div>
        </div>
    );
}

const CONF_TONE: Record<ConfidenceLabel, Tone> = { high: 'success', medium: 'warning', low: 'danger' };

export function ConfidenceBadge({ label, percent }: { label: ConfidenceLabel; percent?: number }) {
    const { t } = useI18n();
    return (
        <Badge tone={CONF_TONE[label]} dot>
            {t(`ai.conf.${label}` as 'ai.conf.high')}
            {percent !== undefined ? <span className="ltr-iso tabular-nums">{percent}%</span> : null}
        </Badge>
    );
}

const URG_TONE: Record<Urgency, Tone> = { routine: 'neutral', soon: 'accent', urgent: 'warning', critical: 'danger' };

export function UrgencyBadge({ urgency }: { urgency: Urgency | null }) {
    const { t } = useI18n();
    if (!urgency) return <span className="text-ink-3">–</span>; // an analysis that failed has none
    return <Badge tone={URG_TONE[urgency]}>{t(`ai.urgency.${urgency}` as 'ai.urgency.routine')}</Badge>;
}

/** "AI-generated, pending doctor review" until a doctor decided; then who/when. */
export function ReviewStatus({ a }: { a: AiAnalysis }) {
    const { t } = useI18n();
    useEffect(() => ensureUrduFont(), []);
    if (a.status === 'done' && a.review_decision === null) {
        const label = a.label ?? FIXED_WARNING.pending;
        return (
            <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-0.5 rounded-full bg-accent-soft px-3 py-1 text-[13px] font-medium text-accent" data-testid="ai-pending">
                <Sparkles className="size-3.5" aria-hidden />
                <span lang="en" dir="ltr">{label.en}</span>
                <span className="opacity-60" aria-hidden>·</span>
                <span lang="ur" dir="rtl" className="ai-ur">{label.ur}</span>
            </span>
        );
    }
    const d: ReviewDecision | null = a.review_decision;
    if (d === null) return null;
    const tone: Tone = d === 'rejected' ? 'danger' : 'success';
    const Icon = d === 'rejected' ? XCircle : d === 'edited' ? Pencil : CheckCircle2;
    return (
        <Badge tone={tone}>
            <Icon className="size-3.5" aria-hidden />
            {t(`ai.decision.${d}` as 'ai.decision.accepted')}
        </Badge>
    );
}

export type LangView = 'both' | Lang;

/** One bilingual text pair in the chosen view: side by side from md up, stacked below. Missing Urdu falls back to English. */
export function PairText({ pair, view, className, urduHidden }: { pair: Pair; view: LangView; className?: string; urduHidden?: boolean }) {
    const showEn = view !== 'ur' || pair.ur === null || urduHidden === true;
    const showUr = view !== 'en' && pair.ur !== null && urduHidden !== true;
    return (
        <div dir="ltr" className={cn('grid gap-x-8 gap-y-2', showEn && showUr && 'md:grid-cols-2')}>
            {showEn ? <LangText lang="en" text={pair.en} className={className} /> : null}
            {showUr && pair.ur !== null ? <LangText lang="ur" text={pair.ur} className={className} /> : null}
        </div>
    );
}

export function SectionTitle({ children, icon }: { children: ReactNode; icon?: ReactNode }) {
    return (
        <h3 className="mb-2 flex items-center gap-2 text-[12px] font-semibold tracking-wide text-ink-3 uppercase rtl:tracking-normal rtl:normal-case">
            {icon}
            {children}
        </h3>
    );
}
