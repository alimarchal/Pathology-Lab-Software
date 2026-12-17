import { useEffect, useState } from 'react';
import { Button, Checkbox, Sheet, Textarea } from '@/components/ui';
import { FormAlert } from '@/components/form';
import { PairText, SectionTitle } from '@/components/ai/parts';
import { aiErrorText } from '@/lib/ai/errors';
import type { AiAnalysis, ReviewDecision } from '@/lib/ai/types';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

export type ReviewMode = 'accept' | 'edit' | 'reject';

interface Props {
    mode: ReviewMode | null;
    analysis: AiAnalysis;
    onClose: () => void;
    onDone: (a: AiAnalysis) => void;
}

const DECISION: Record<ReviewMode, ReviewDecision> = { accept: 'accepted', edit: 'edited', reject: 'rejected' };

/** Doctor decision sheets (translucent, blurred). Accept = as written; Edit = change the text first; Reject = discard. The decision is audited by the server. */
export function ReviewSheet({ mode, analysis: a, onClose, onDone }: Props) {
    const { t } = useI18n();
    const [en, setEn] = useState('');
    const [ur, setUr] = useState('');
    const [note, setNote] = useState('');
    const [print, setPrint] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [fields, setFields] = useState<Record<string, string>>({});

    useEffect(() => {
        if (mode === null) return;
        setEn(a.summary?.en ?? '');
        setUr(a.summary?.ur ?? '');
        setNote('');
        setPrint(true);
        setError(null);
        setFields({});
    }, [mode, a.id, a.summary?.en, a.summary?.ur]);

    if (mode === null) return null;

    const submit = async () => {
        setBusy(true);
        setError(null);
        setFields({});
        try {
            const body: Record<string, unknown> = { decision: DECISION[mode] };
            if (mode === 'edit') {
                body.edited_text = en.trim();
                if (ur.trim() !== '') body.edited_text_ur = ur.trim();
            }
            if (note.trim() !== '') body.note = note.trim();
            let res = await api.post<{ data: { analysis: AiAnalysis } }>(`/lab/ai/analyses/${a.id}/review`, body);
            if (mode !== 'reject' && print) res = await api.post<{ data: { analysis: AiAnalysis } }>(`/lab/ai/analyses/${a.id}/print`, { print: true });
            onDone(res.data.analysis);
        } catch (e) {
            if (e instanceof HttpError && e.status === 422 && Object.keys(e.firstErrors).length > 0) setFields(e.firstErrors);
            setError(aiErrorText(e, t));
        } finally {
            setBusy(false);
        }
    };

    const title = mode === 'accept' ? t('ai.review.acceptTitle') : mode === 'edit' ? t('ai.review.editTitle') : t('ai.review.rejectTitle');
    const desc = mode === 'accept' ? t('ai.review.acceptDesc') : mode === 'edit' ? t('ai.review.editDesc') : t('ai.review.rejectDesc');

    return (
        <Sheet
            open
            glass
            placement="center"
            onClose={onClose}
            title={title}
            description={desc}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant={mode === 'reject' ? 'danger' : 'primary'} loading={busy} onClick={() => void submit()} disabled={mode === 'edit' && en.trim() === ''} data-testid="ai-review-confirm">
                        {mode === 'accept' ? t('ai.accept') : mode === 'edit' ? t('ai.saveAccept') : t('ai.reject')}
                    </Button>
                </>
            }
        >
            <div className="flex flex-col gap-4">
                <FormAlert message={error} />
                {mode === 'accept' ? (
                    <div className="rounded-xl bg-surface-2/70 p-4 ring-1 ring-line">
                        <SectionTitle>{t('ai.note')}</SectionTitle>
                        <PairText pair={a.doctor_note ?? a.summary ?? { en: '', ur: null }} view="both" urduHidden={a.urdu?.hidden} className="text-[14px] text-ink" />
                    </div>
                ) : null}
                {mode === 'edit' ? (
                    <>
                        <Textarea label={t('ai.review.textEn')} rows={5} value={en} onChange={(e) => setEn(e.target.value)} error={fields.edited_text} dir="ltr" data-autofocus data-testid="ai-edit-en" required />
                        {!a.urdu?.hidden ? (
                            <Textarea label={t('ai.review.textUr')} hint={t('ai.review.textUrHint')} rows={5} value={ur} onChange={(e) => setUr(e.target.value)} error={fields.edited_text_ur} dir="rtl" lang="ur" className="ai-ur" data-testid="ai-edit-ur" />
                        ) : null}
                    </>
                ) : null}
                <Textarea label={t('ai.review.note')} rows={2} value={note} onChange={(e) => setNote(e.target.value)} placeholder={mode === 'reject' ? t('ai.review.rejectNotePh') : undefined} />
                {mode !== 'reject' ? <Checkbox label={t('ai.review.print')} checked={print} onChange={(e) => setPrint(e.target.checked)} hint={t('ai.review.printHint')} /> : null}
            </div>
        </Sheet>
    );
}
