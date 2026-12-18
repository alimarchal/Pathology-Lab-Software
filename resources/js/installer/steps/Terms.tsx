import { useState } from 'react';
import { Input, Checkbox } from '@/components/ui';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Payload } from '../types';
import { Notice, PageTitle, StepFooter } from '../ui';
import type { StepProps } from './shared';

export default function Terms({ s, merge, go, prev, next }: StepProps) {
    const { t } = useT();
    const terms = s.terms!;
    const [name, setName] = useState(terms.name);
    const [accept, setAccept] = useState(terms.accepted);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | null>(null);

    const submit = async () => {
        setBusy(true);
        setErr(null);
        try {
            merge(await post<Payload>('terms', { accept: true, name }));
            if (next) go(next);
        } catch (x) {
            setErr(x instanceof ApiError ? x.message : t('common.error.generic'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <div>
            <PageTitle title={t('terms.title')} lead={t('terms.lead')} />
            {terms.is_template ? <div className="mb-4"><Notice tone="warning">{t('terms.template')}</Notice></div> : null}
            <div className="rounded-2xl bg-surface-2/60 ring-1 ring-line">
                <div className="flex items-center justify-between gap-3 border-b border-line px-5 py-3">
                    <h2 className="text-[15px] font-semibold text-ink">{terms.title}</h2>
                    <span className="text-xs text-ink-3">{t('terms.version', { v: terms.version })}</span>
                </div>
                <div role="region" aria-label={t('terms.scroll')} tabIndex={0} dir="ltr" className="max-h-[46vh] overflow-y-auto px-5 py-4 text-left text-[14px] leading-relaxed text-ink-2" data-testid="terms-text">
                    {terms.sections.map((sec) => (
                        <section key={sec.heading} className="mb-4 last:mb-0">
                            <h3 className="mb-1 font-semibold text-ink">{sec.heading}</h3>
                            <p>{sec.body}</p>
                        </section>
                    ))}
                </div>
            </div>
            <div className="mt-5 grid gap-4">
                <Input label={t('terms.name')} hint={t('terms.name.hint')} value={name} onChange={(e) => setName(e.target.value)} autoComplete="name" required maxLength={150} />
                <Checkbox label={t('terms.accept')} checked={accept} onChange={(e) => setAccept(e.target.checked)} data-testid="accept" />
            </div>
            {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
            <StepFooter onBack={() => prev && go(prev)} onNext={submit} busy={busy} nextDisabled={!accept || name.trim().length < 2} />
        </div>
    );
}
