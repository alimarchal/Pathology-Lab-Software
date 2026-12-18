import { useState } from 'react';
import { Head } from '@inertiajs/react';
import { CheckCircle2, Star } from 'lucide-react';
import { Button, Card, Textarea } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/cn';

interface Props { state: 'open' | 'answered' | 'expired' | 'invalid'; lab: string | null; token: string | null }

/** The patient's feedback form: five large stars, an optional comment. No login, nothing about the patient is shown. */
export default function PublicFeedback({ state, lab, token }: Props) {
    const { t, locale, setLocale } = useI18n();
    useTheme();
    const [rating, setRating] = useState(0);
    const [comment, setComment] = useState('');
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const submit = async () => {
        if (rating < 1 || !token) return;
        setBusy(true);
        setError(null);
        try {
            await api.post(`/feedback/${token}`, { rating, comment: comment.trim() === '' ? null : comment.trim() });
            setDone(true);
        } catch (e) {
            setError(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    const labels = [t('fb.r1'), t('fb.r2'), t('fb.r3'), t('fb.r4'), t('fb.r5')];

    return (
        <div className="min-h-dvh bg-bg px-4 py-8" data-testid="feedback-page">
            <Head title={t('fb.title')}><meta name="robots" content="noindex,nofollow" /></Head>
            <div className="mx-auto flex max-w-[480px] flex-col gap-4">
                <div className="flex justify-end"><button type="button" onClick={() => setLocale(locale === 'ur' ? 'en' : 'ur')} className="h-9 rounded-full px-3 text-[13px] font-medium text-ink-2 hover:bg-hover">{locale === 'ur' ? 'English' : 'اردو'}</button></div>
                <Card className="p-6">
                    {state === 'open' && !done ? (
                        <>
                            <h1 className="text-[24px] leading-8 font-semibold tracking-tight text-ink">{t('fb.title')}</h1>
                            <p className="mt-1 text-[15px] text-ink-3">{t('fb.ask', { lab: lab ?? '' })}</p>
                            <div role="radiogroup" aria-label={t('fb.title')} className="mt-6 flex justify-between gap-1" data-testid="feedback-stars">
                                {[1, 2, 3, 4, 5].map((n) => (
                                    <button key={n} type="button" role="radio" aria-checked={rating === n} aria-label={`${n} - ${labels[n - 1]}`} onClick={() => setRating(n)}
                                        className={cn('grid size-14 place-items-center rounded-2xl ring-1 transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent', n <= rating ? 'bg-warning-soft text-warning ring-warning' : 'bg-surface text-ink-3 ring-line hover:bg-hover')}>
                                        <Star className={cn('size-7', n <= rating && 'fill-current')} aria-hidden />
                                    </button>
                                ))}
                            </div>
                            <p className="mt-2 h-5 text-center text-[14px] font-medium text-ink-2" aria-live="polite">{rating > 0 ? labels[rating - 1] : ''}</p>
                            <div className="mt-4"><Textarea label={t('fb.comment')} hint={t('fb.commentHint')} maxLength={1000} value={comment} onChange={(e) => setComment(e.target.value)} data-testid="feedback-comment" /></div>
                            {error ? <p role="alert" className="mt-3 text-[14px] text-danger">{error}</p> : null}
                            <Button className="mt-5 w-full" size="lg" variant="primary" loading={busy} disabled={rating < 1} onClick={() => void submit()} data-testid="feedback-submit">{t('fb.submit')}</Button>
                            <p className="mt-4 text-center text-[12px] text-ink-3">{t('fb.privacy')}</p>
                        </>
                    ) : done ? (
                        <div className="py-6 text-center" data-testid="feedback-thanks"><CheckCircle2 className="mx-auto size-12 text-success" aria-hidden /><h1 className="mt-3 text-[22px] font-semibold text-ink">{t('fb.thanks')}</h1><p className="mt-1 text-[15px] text-ink-3">{t('fb.thanksHint')}</p></div>
                    ) : (
                        <div className="py-6 text-center" data-testid="feedback-closed"><h1 className="text-[22px] font-semibold text-ink">{t(`fb.state.${state}` as 'fb.state.answered')}</h1><p className="mt-1 text-[15px] text-ink-3">{t(`fb.state.${state}Hint` as 'fb.state.answeredHint')}</p></div>
                    )}
                </Card>
            </div>
        </div>
    );
}
