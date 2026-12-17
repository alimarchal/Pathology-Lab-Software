import { useState } from 'react';
import { Copy, Download, ShieldAlert, ShieldCheck } from 'lucide-react';
import { BooksPage, ErrorBox } from '@/components/books/kit';
import { Badge, Button, Card, CardHeader, useToast } from '@/components/ui';
import { ACC, downloadText } from '@/lib/accounting';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

interface Verify {
    checked: number;
    head_seq: number;
    head_hash: string | null;
    problems: string[];
    ok: boolean;
}

/** Re-walk the SHA-256 hash chain of every posted entry. The head hash is meant to be written down OUTSIDE the database. */
export default function Integrity() {
    const { t } = useI18n();
    const toast = useToast();
    const [result, setResult] = useState<(Verify & { at: Date }) | null>(null);
    const [running, setRunning] = useState(false);
    const [error, setError] = useState<HttpError | Error | null>(null);

    const run = (): void => {
        setRunning(true);
        setError(null);
        api.get<Verify>(`${ACC}/ledger/verify`)
            .then((r) => setResult({ ...r, at: new Date() }))
            .catch((e: unknown) => setError(e instanceof Error ? e : new Error(t('common.error'))))
            .finally(() => setRunning(false));
    };
    const certificate = (): void => {
        if (!result) return;
        const lines = [`${t('acc.integrity.title')}`, `${t('acc.integrity.verifiedAt')}: ${result.at.toISOString()}`, `${t('acc.integrity.checked')}: ${result.checked}`, `${t('acc.integrity.headSeq')}: ${result.head_seq}`, `${t('acc.integrity.headHash')}: ${result.head_hash ?? ''}`, `${t('acc.integrity.result')}: ${result.ok ? 'OK' : `${result.problems.length} problem(s)`}`, ...result.problems];
        downloadText(`ledger-head-${result.head_seq}.txt`, lines.join('\r\n'), 'text/plain;charset=utf-8');
    };

    return (
        <BooksPage title={t('acc.integrity.title')} subtitle={t('acc.integrity.intro')} crumbs={[{ label: t('acc.nav.periods'), href: '/books/periods' }, { label: t('acc.integrity.title') }]}
            actions={<Button variant="primary" icon={<ShieldCheck className="size-4" aria-hidden />} loading={running} onClick={run} data-testid="run-verify">{result ? t('acc.integrity.runAgain') : t('acc.integrity.run')}</Button>}>
            <div className="flex flex-col gap-5">
                {error ? <ErrorBox error={error} onRetry={run} /> : null}
                {!result && !running && !error ? (
                    <Card className="p-8 text-center">
                        <ShieldCheck className="mx-auto size-10 text-ink-3" strokeWidth={1.4} aria-hidden />
                        <p className="mt-3 text-[15px] font-semibold text-ink">{t('acc.integrity.idleTitle')}</p>
                        <p className="mx-auto mt-1 max-w-lg text-[14px] text-ink-3">{t('acc.integrity.idleHint')}</p>
                    </Card>
                ) : null}
                {running ? <Card className="p-8 text-center text-[14px] text-ink-2" role="status">{t('acc.verify.running')}</Card> : null}
                {result && !running ? (
                    <Card data-testid="verify-result">
                        <CardHeader title={result.ok ? t('acc.integrity.okTitle') : t('acc.integrity.badTitle')} description={t('acc.integrity.verifiedAtLine', { date: formatDate(result.at, true) })} action={result.ok ? <Badge tone="success" dot>{t('acc.integrity.intact')}</Badge> : <Badge tone="danger" dot>{t('acc.integrity.tampered')}</Badge>} />
                        <dl className="grid grid-cols-1 gap-x-6 gap-y-4 px-6 pb-6 md:grid-cols-3">
                            <div><dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.integrity.checked')}</dt><dd className="mt-1 text-[22px] font-semibold text-ink" data-testid="verify-checked">{result.checked}</dd></div>
                            <div><dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.integrity.headSeq')}</dt><dd className="mt-1 text-[22px] font-semibold text-ink" data-testid="verify-seq"><bdi dir="ltr">#{result.head_seq}</bdi></dd></div>
                            <div className="md:col-span-3">
                                <dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.integrity.headHash')}</dt>
                                <dd className="mt-1 flex flex-wrap items-center gap-2">
                                    <code dir="ltr" className="break-all rounded-lg bg-active px-3 py-2 font-mono text-[13px] text-ink" data-testid="verify-hash">{result.head_hash ?? '-'}</code>
                                    {result.head_hash ? <Button size="sm" icon={<Copy className="size-3.5" aria-hidden />} onClick={() => { void navigator.clipboard?.writeText(result.head_hash ?? ''); toast.success(t('acc.copied')); }}>{t('acc.copy')}</Button> : null}
                                    <Button size="sm" icon={<Download className="size-3.5" aria-hidden />} onClick={certificate}>{t('acc.integrity.download')}</Button>
                                </dd>
                                <dd className="mt-2 max-w-3xl text-[13px] text-ink-3">{t('acc.integrity.keepOutside')}</dd>
                            </div>
                        </dl>
                        {result.problems.length ? (
                            <div role="alert" className="border-t border-line px-6 py-4">
                                <p className="flex items-center gap-2 text-[14px] font-semibold text-danger"><ShieldAlert className="size-4" aria-hidden />{t('acc.integrity.problems', { n: result.problems.length })}</p>
                                <ul className="mt-2 list-disc ps-5 text-[13px] text-danger">{result.problems.map((p, i) => <li key={i}>{p}</li>)}</ul>
                            </div>
                        ) : null}
                    </Card>
                ) : null}
            </div>
        </BooksPage>
    );
}
