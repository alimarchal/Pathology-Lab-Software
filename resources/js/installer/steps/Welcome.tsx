import { useState, type FormEvent } from 'react';
import { KeyRound } from 'lucide-react';
import { Button, Input } from '@/components/ui';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Payload } from '../types';
import { CopyCommand, Notice, PageTitle, StepFooter } from '../ui';
import type { StepProps } from './shared';

export default function Welcome({ s, merge, go, next, setLocale }: StepProps & { setLocale: (l: 'en' | 'ur') => void }) {
    const { t, locale } = useT();
    const [key, setKey] = useState('');
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const unlock = async (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setErr(null);
        try {
            const p = await post<Payload>('unlock', { key });
            merge(p);
        } catch (x) {
            setErr(x instanceof ApiError ? (x.errors.key?.[0] ?? x.message) : t('common.error.generic'));
        } finally {
            setBusy(false);
        }
    };

    const start = async () => {
        setBusy(true);
        try {
            merge(await post<Payload>('welcome'));
            if (next) go(next);
        } catch (x) {
            setErr(x instanceof ApiError ? x.message : t('common.error.generic'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div>
            <PageTitle title={t('welcome.title')} lead={t('welcome.lead')} />

            <fieldset className="mb-6">
                <legend className="mb-2 text-[13px] font-medium text-ink-2">{t('welcome.language')}</legend>
                <div className="inline-flex rounded-xl bg-surface-2 p-1" role="radiogroup">
                    {(['en', 'ur'] as const).map((l) => (
                        <button key={l} type="button" role="radio" aria-checked={locale === l} onClick={() => setLocale(l)} className={`min-h-9 rounded-lg px-4 text-sm font-medium transition ${locale === l ? 'bg-surface text-ink shadow-sm' : 'text-ink-3 hover:text-ink'}`}>
                            {l === 'en' ? 'English' : 'اردو'}
                        </button>
                    ))}
                </div>
            </fieldset>

            {!s.unlocked ? (
                <form onSubmit={unlock} className="rounded-2xl bg-surface-2/60 p-5 ring-1 ring-line" aria-labelledby="key-title">
                    <h2 id="key-title" className="mb-1 flex items-center gap-2 text-[17px] font-semibold text-ink">
                        <KeyRound className="size-5 text-accent" aria-hidden /> {t('welcome.key.title')}
                    </h2>
                    <p className="mb-3 text-[14px] text-ink-2">{t('welcome.key.lead')}</p>
                    <CopyCommand text="php artisan lab:install-key" />
                    <p className="mt-2 mb-4 text-[13px] text-ink-3">{t('welcome.key.file')}</p>
                    <Input label={t('welcome.key.label')} value={key} onChange={(e) => setKey(e.target.value)} placeholder={t('welcome.key.placeholder')} autoComplete="off" spellCheck={false} dir="ltr" required error={err ?? undefined} className="font-mono tracking-wider uppercase" />
                    <Button type="submit" variant="primary" size="lg" className="mt-4 w-full sm:w-auto" loading={busy} disabled={key.trim() === ''}>
                        {t('welcome.key.unlock')}
                    </Button>
                </form>
            ) : (
                <>
                    {!s.key_required ? <Notice tone="accent">{t('welcome.local')}</Notice> : null}
                    <section className="mt-5" aria-labelledby="checklist">
                        <h2 id="checklist" className="mb-3 text-[17px] font-semibold text-ink">
                            {t('welcome.checklist.title')}
                        </h2>
                        <ul className="flex flex-col gap-2.5 text-[14px] text-ink-2">
                            {(['db', 'company', 'owner', 'logo', 'optional'] as const).map((k) => (
                                <li key={k} className="flex gap-3">
                                    <span className="mt-2 size-1.5 shrink-0 rounded-full bg-accent-solid" aria-hidden />
                                    <span>{t(`welcome.checklist.${k}`)}</span>
                                </li>
                            ))}
                        </ul>
                    </section>
                    {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
                    <StepFooter hideBack onNext={start} nextLabel={t('welcome.start')} busy={busy} />
                </>
            )}
        </div>
    );
}
