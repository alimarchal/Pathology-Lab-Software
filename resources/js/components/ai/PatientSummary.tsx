import { useState } from 'react';
import { CheckCircle2, FileText, Pencil } from 'lucide-react';
import { Badge, Button, Select, Textarea, useToast } from '@/components/ui';
import { SectionTitle } from '@/components/ai/parts';
import { aiErrorText } from '@/lib/ai/errors';
import { LangText } from '@/lib/ai/text';
import type { AiAnalysis, Lang } from '@/lib/ai/types';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface Props {
    analysis: AiAnalysis;
    languages: ReadonlyArray<Lang>;
    canReview: boolean;
    onChange: (a: AiAnalysis) => void;
}

type Reply = { data: { analysis: AiAnalysis } };

/**
 * Entry point for the plain-language patient summary (addendum 17b): the doctor writes it from an accepted analysis, may edit it, and approves it.
 * Only an approved summary is ever visible to the patient. Lives on the AI card, so it shows on the order, analysis and portal-review screens alike.
 */
export function PatientSummary({ analysis: a, languages, canReview, onChange }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const ps = a.patient_summary ?? null;
    const accepted = a.review_decision === 'accepted' || a.review_decision === 'edited';
    const [lang, setLang] = useState<Lang>(ps?.language ?? languages[0] ?? 'en');
    const [busy, setBusy] = useState(false);
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState('');

    if (!accepted || (!canReview && !ps?.approved)) return null;

    const run = async (fn: () => Promise<Reply>, done: string) => {
        setBusy(true);
        try {
            const r = await fn();
            onChange(r.data.analysis);
            setEditing(false);
            toast.success(done);
        } catch (e) {
            toast.error(aiErrorText(e, t));
        } finally {
            setBusy(false);
        }
    };
    const generate = () => run(() => api.post<Reply>(`/lab/ai/analyses/${a.id}/patient-summary`, { language: lang }), t('ia.ps.generated'));
    const approve = (text?: string) => run(() => api.post<Reply>(`/lab/ai/analyses/${a.id}/patient-summary/approve`, text === undefined ? {} : { text }), t('ia.ps.done'));

    return (
        <section aria-label={t('ia.ps.title')} className="rounded-xl bg-surface-2/60 p-4 ring-1 ring-line" data-testid="ai-patient-summary">
            <SectionTitle icon={<FileText className="size-3.5" aria-hidden />}>{t('ia.ps.title')}</SectionTitle>
            <p className="mb-3 text-[13px] text-ink-3">{t('ia.ps.hint')}</p>

            {ps ? (
                <div className="mb-3">
                    <div className="mb-2"><Badge tone={ps.approved ? 'success' : 'warning'} dot>{ps.approved ? t('ia.ps.approved') : t('ia.ps.draft')}</Badge></div>
                    {editing ? (
                        <Textarea label={t('ia.ps.edit')} rows={6} value={draft} onChange={(e) => setDraft(e.target.value)} dir={ps.language === 'ur' ? 'rtl' : 'ltr'} data-testid="ps-edit" />
                    ) : (
                        <LangText lang={ps.language} text={ps.text} className="text-[14px] leading-relaxed text-ink" />
                    )}
                </div>
            ) : null}

            {canReview ? (
                <div className="flex flex-wrap items-end gap-3">
                    {languages.length > 1 ? (
                        <div className="w-40"><Select label={t('ia.ps.language')} value={lang} onChange={(e) => setLang(e.target.value as Lang)} options={languages.map((l) => ({ value: l, label: l === 'ur' ? 'اردو' : 'English' }))} /></div>
                    ) : null}
                    <Button onClick={() => void generate()} loading={busy && !editing} data-testid="ps-generate">{ps ? t('ia.ps.regenerate') : t('ia.ps.generate')}</Button>
                    {ps && !ps.approved && !editing ? (
                        <>
                            <Button icon={<Pencil className="size-4" aria-hidden />} onClick={() => { setDraft(ps.text); setEditing(true); }} disabled={busy}>{t('ia.ps.edit')}</Button>
                            <Button variant="primary" icon={<CheckCircle2 className="size-4" aria-hidden />} onClick={() => void approve()} loading={busy} data-testid="ps-approve">{t('ia.ps.approve')}</Button>
                        </>
                    ) : null}
                    {ps && editing ? <Button variant="primary" icon={<CheckCircle2 className="size-4" aria-hidden />} onClick={() => void approve(draft)} loading={busy} data-testid="ps-approve-edited">{t('ia.ps.approve')}</Button> : null}
                </div>
            ) : null}
        </section>
    );
}
