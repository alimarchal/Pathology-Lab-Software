import { useCallback, useEffect, useState } from 'react';
import { RefreshCw } from 'lucide-react';
import { Button } from '@/components/ui';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Check, Payload } from '../types';
import { CheckList, Notice, PageTitle, StepFooter } from '../ui';
import type { StepProps } from './shared';

export default function Requirements({ merge, go, prev, next }: StepProps) {
    const { t } = useT();
    const [checks, setChecks] = useState<Check[] | null>(null);
    const [busy, setBusy] = useState(false);
    const [fixing, setFixing] = useState<string | null>(null);
    const [msg, setMsg] = useState<{ ok: boolean; text: string } | null>(null);

    const run = useCallback(async () => {
        setBusy(true);
        try {
            const r = await post<Payload & { checks: Check[] }>('requirements');
            setChecks(r.checks);
            merge(r);
        } catch (x) {
            setMsg({ ok: false, text: x instanceof ApiError ? x.message : t('common.error.generic') });
        } finally {
            setBusy(false);
        }
    }, [merge, t]);

    useEffect(() => {
        void run();
    }, [run]);

    const fix = async (fixName: string, key: string) => {
        setFixing(key);
        setMsg(null);
        try {
            const r = await post<{ result: { ok: boolean; message: string }; checks: Check[] }>('fix', { fix: fixName });
            setMsg({ ok: r.result.ok, text: r.result.message });
            await run();
        } catch (x) {
            setMsg({ ok: false, text: x instanceof ApiError ? x.message : t('common.error.generic') });
        } finally {
            setFixing(null);
        }
    };

    const count = (st: string) => checks?.filter((c) => c.status === st).length ?? 0;
    const failed = count('fail') > 0;

    return (
        <div>
            <PageTitle title={t('req.title')} lead={t('req.lead')} />
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm font-medium text-ink" role="status" data-testid="req-summary">
                    {checks ? t('req.summary', { pass: count('pass'), warn: count('warn'), fail: count('fail') }) : t('req.checking')}
                </p>
                <Button size="sm" variant="secondary" onClick={() => void run()} loading={busy} icon={<RefreshCw className="size-3.5" aria-hidden />}>
                    {t('req.recheck')}
                </Button>
            </div>
            {msg ? <div className="mb-4"><Notice tone={msg.ok ? 'success' : 'danger'} role="status">{msg.text}</Notice></div> : null}
            {checks ? <CheckList checks={checks} groups onFix={fix} fixing={fixing} /> : null}
            {checks && !failed ? <div className="mt-4"><Notice tone="success">{t('req.all_ok')}</Notice></div> : null}
            {failed ? <div className="mt-4"><Notice tone="danger" role="alert">{t('req.blocked')}</Notice></div> : null}
            <StepFooter onBack={() => prev && go(prev)} onNext={() => next && go(next)} nextDisabled={!checks || failed} busy={busy && !checks} />
        </div>
    );
}
