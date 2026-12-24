import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronDown, CloudOff, Sparkles, WifiOff } from 'lucide-react';
import { Button, SelectBox, Skeleton, controlClass } from '@/components/ui';
import { AnalysisCard, failedBecauseOffline } from '@/components/ai/AnalysisCard';
import { AiWarningBox, ConfidenceBadge, ReviewStatus } from '@/components/ai/parts';
import { aiErrorText } from '@/lib/ai/errors';
import type { AiAnalysis, OrderAiPayload } from '@/lib/ai/types';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';
import { useFeature, usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';

const POLL_MS = 1500;
const GIVE_UP_MS = 5 * 60 * 1000;

/** What the bar above the results needs to know: nothing yet, being written, waiting for the doctor, or accepted (it prints on the report). */
export type AiStatus = 'off' | 'none' | 'running' | 'waiting' | 'accepted';

interface RequestFailure {
    reason: string | null;
    text: string;
}

/**
 * "Analyse with AI" panel for one order: approval/result screen and order view. Self-contained (fetches its own data), renders nothing for users
 * without ai.view, and tells the truth when AI is off, lacks consent, has no key or the network is down.
 */
export function AiPanel({ orderId, onStatus }: { orderId: string; onStatus?: (s: AiStatus) => void }) {
    const { t, locale } = useI18n();
    const { can } = usePermission();
    const [data, setData] = useState<OrderAiPayload | null>(null);
    const [loadFailed, setLoadFailed] = useState(false);
    const [open, setOpen] = useState(true);
    const [pickedId, setPickedId] = useState<string | null>(null);
    const [running, setRunning] = useState<{ id: string; status: string; since: number } | null>(null);
    const [elapsed, setElapsed] = useState(0);
    const [test, setTest] = useState('');   // '' = the whole visit
    const [failure, setFailure] = useState<RequestFailure | null>(null);
    const [online, setOnline] = useState(typeof navigator === 'undefined' ? true : navigator.onLine);
    const alive = useRef(true);

    const aiOn = useFeature('ai');   // off = the panel is not there at all (no "AI is off" note); the switch lives in Settings > AI
    const allowed = can('ai.view') && aiOn;

    const load = useCallback(async () => {
        try {
            const r = await api.get<OrderAiPayload>(`/lab/ai/orders/${orderId}/analyses`);
            if (!alive.current) return;
            setData(r);
            setLoadFailed(false);
            const live = r.analyses.find((a) => a.status === 'queued' || a.status === 'running');
            if (live) setRunning((cur) => cur ?? { id: live.id, status: live.status, since: Date.now() });
        } catch (e) {
            if (!alive.current) return;
            if (e instanceof HttpError && e.status === 403) setData(null);
            else setLoadFailed(true);
        }
    }, [orderId]);

    useEffect(() => {
        alive.current = true;
        if (allowed) void load();
        return () => {
            alive.current = false;
        };
    }, [allowed, load]);

    useEffect(() => {
        const up = () => setOnline(true);
        const down = () => setOnline(false);
        window.addEventListener('online', up);
        window.addEventListener('offline', down);
        return () => {
            window.removeEventListener('online', up);
            window.removeEventListener('offline', down);
        };
    }, []);

    // progress clock while a request is pending, then poll the queued/running analysis until it is done or failed
    const runningId = running?.id ?? null;
    const startedAt = running?.since ?? null;
    useEffect(() => {
        if (startedAt === null) return;
        const tick = window.setInterval(() => setElapsed(Math.round((Date.now() - startedAt) / 1000)), 500);
        return () => window.clearInterval(tick);
    }, [startedAt]);

    useEffect(() => {
        if (runningId === null || runningId === '' || startedAt === null) return;
        const poll = window.setInterval(() => {
            void (async () => {
                try {
                    const r = await api.get<{ analysis: AiAnalysis }>(`/lab/ai/analyses/${runningId}`);
                    if (!alive.current) return;
                    if (r.analysis.status === 'done' || r.analysis.status === 'failed') {
                        setRunning(null);
                        setPickedId(r.analysis.id);
                        await load();
                    } else {
                        setRunning((cur) => (cur ? { ...cur, status: r.analysis.status } : cur));
                    }
                } catch {
                    /* transient: keep polling until give-up */
                }
                if (Date.now() - startedAt > GIVE_UP_MS) {
                    setRunning(null);
                    setFailure({ reason: 'timeout', text: t('ai.err.timeout') });
                }
            })();
        }, POLL_MS);
        return () => window.clearInterval(poll);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [runningId, startedAt, load]);

    const analyse = async () => {
        setFailure(null);
        setElapsed(0);
        setRunning({ id: '', status: 'running', since: Date.now() });
        try {
            const r = await api.post<{ data: { analysis: AiAnalysis; created: boolean } }>(`/lab/ai/orders/${orderId}/analyses`, test ? { order_item_id: test } : {});
            const a = r.data.analysis;
            setPickedId(a.id);
            if (a.status === 'queued' || a.status === 'running') {
                setRunning((cur) => ({ id: a.id, status: a.status, since: cur?.since ?? Date.now() }));
            } else {
                setRunning(null);
                await load();
            }
        } catch (e) {
            setRunning(null);
            setFailure({ reason: e instanceof HttpError ? e.reason : null, text: aiErrorText(e, t) });
            if (!navigator.onLine || !(e instanceof HttpError)) setLoadFailed(true);
        }
    };

    const status: AiStatus = !allowed || data === null || !data.ai.active ? 'off'
        : running !== null ? 'running'
            : data.analyses.some((a) => a.status === 'done' && a.review_decision === null) ? 'waiting'
                : data.analyses.some((a) => a.printed_on_report) ? 'accepted' : 'none';
    useEffect(() => { onStatus?.(status); }, [status, onStatus]);

    const replace = (a: AiAnalysis) => setData((d) => (d ? { ...d, analyses: d.analyses.map((x) => (x.id === a.id ? { ...x, ...a } : x)) } : d));

    if (!allowed) return null;

    const shell = (children: React.ReactNode, aside?: React.ReactNode) => (
        <section aria-labelledby="ai-panel-title" className="ai-panel ai-glass no-print rounded-2xl" data-testid="ai-panel">
            <div className="flex flex-wrap items-center gap-3 px-5 py-4 sm:px-6">
                <button type="button" onClick={() => setOpen((o) => !o)} aria-expanded={open} aria-controls="ai-panel-body" className="flex min-w-0 flex-1 basis-72 items-center gap-3 text-start">
                    <span className="grid size-9 shrink-0 place-items-center rounded-xl bg-accent-soft text-accent"><Sparkles className="size-[18px]" aria-hidden /></span>
                    <span className="min-w-0">
                        <h2 id="ai-panel-title" className="text-[16px] font-semibold tracking-tight text-ink">{t('ai.panel.title')}</h2>
                        <span className="block text-[13px] text-ink-3">{t('ai.panel.subtitle')}</span>
                    </span>
                    <ChevronDown className={cn('ms-auto size-4 shrink-0 text-ink-3 transition', open && 'rotate-180')} aria-hidden />
                </button>
                {aside}
            </div>
            {open ? <div id="ai-panel-body" className="px-5 pb-5 sm:px-6 sm:pb-6">{children}</div> : null}
        </section>
    );

    if (data === null && !loadFailed) return shell(<Skeleton className="h-16 w-full" />);

    // offline / unreachable server
    if (loadFailed || !online) {
        return shell(<Unavailable icon={<WifiOff className="size-5" aria-hidden />} title={t('ai.unavailable')} body={t('ai.unavailable.hintNet')} action={<Button onClick={() => void load()}>{t('ai.retry')}</Button>} />);
    }
    if (data === null) return null;

    const state = data.ai.state;
    const canConfigure = can('ai.configure');
    if (state === 'off' || state === 'platform_off') {
        if (!canConfigure) return null;
        return shell(<p className="text-[14px] text-ink-2" data-testid="ai-off">{t(state === 'platform_off' ? 'ai.off.platform' : 'ai.off.company')} <Link href="/lab/ai/settings" className="font-medium text-accent underline">{t('ai.openSettings')}</Link></p>);
    }
    if (state === 'consent_missing') {
        return shell(
            <p className="text-[14px] text-ink-2" data-testid="ai-consent-missing">
                <strong className="font-semibold text-ink">{t('ai.consent.missing')}</strong> {t(canConfigure ? 'ai.consent.missingAdmin' : 'ai.consent.missingUser')}{' '}
                {canConfigure ? <Link href="/lab/ai/settings" className="font-medium text-accent underline">{t('ai.openSettings')}</Link> : null}
            </p>,
        );
    }

    const noModels = state === 'no_models';
    const list = data.analyses;
    const current: AiAnalysis | undefined = list.find((a) => a.id === pickedId) ?? list.find((a) => a.status === 'done') ?? list[0];
    const earlier = list.filter((a) => a.id !== current?.id);
    const canRun = data.can.request && !noModels && running === null;

    const tests = data.tests ?? [];
    const nameOf = (a: AiAnalysis) => tests.find((x) => x.id === a.order_item_id)?.name ?? (tests.length > 1 ? t('ai.scope.all') : null);
    const button = data.can.request ? (
        <Button variant="primary" icon={<Sparkles className="size-4" aria-hidden />} onClick={() => void analyse()} disabled={!canRun} loading={running !== null} data-testid="ai-analyse">
            {running !== null ? t('ai.analysing') : current && current.status === 'done' ? t('ai.analyseAgain') : t('ai.analyse')}
        </Button>
    ) : null;
    const cta = button && tests.length > 1 ? (
        <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto">
            <SelectBox aria-label={t('ai.scope')} className={cn(controlClass, 'min-w-0 flex-1 sm:w-64')} value={test} disabled={!canRun} onChange={(e) => { setTest(e.target.value); const seen = list.find((a) => (a.order_item_id ?? '') === e.target.value); if (seen) setPickedId(seen.id); }} data-testid="ai-scope">
                <option value="">{t('ai.scope.all')}</option>
                {tests.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}
            </SelectBox>
            {button}
        </div>
    ) : button;

    return shell(
        <div className="flex flex-col gap-5">
            {noModels ? <Unavailable icon={<CloudOff className="size-5" aria-hidden />} title={t('ai.unavailable')} body={t('ai.unavailable.hintKey')} action={canConfigure ? <Link href="/lab/ai/settings" className="text-[14px] font-medium text-accent underline">{t('ai.openSettings')}</Link> : null} /> : null}

            {failure ? (
                <div role="alert" className="flex flex-wrap items-center gap-3 rounded-xl bg-danger-soft px-4 py-3 text-[14px] text-danger" data-testid="ai-request-error" data-reason={failure.reason ?? ''}>
                    <span className="min-w-0 flex-1 font-medium">{failure.text}</span>
                    {(failure.reason === 'budget_exceeded') && canConfigure ? <Link href="/lab/ai/usage" className="font-semibold underline">{t('ai.viewUsage')}</Link> : null}
                </div>
            ) : null}

            {running ? (
                <div role="status" aria-live="polite" className="rounded-xl bg-surface-2/70 p-4 ring-1 ring-line" data-testid="ai-progress">
                    <div className="flex items-center justify-between gap-3 text-[14px]">
                        <span className="font-medium text-ink">{running.status === 'queued' ? t('ai.progress.queued') : t('ai.progress.running')}</span>
                        <span className="ltr-iso text-ink-3 tabular-nums">{elapsed}s</span>
                    </div>
                    <div className="mt-3 h-1.5 overflow-hidden rounded-full bg-active" aria-hidden>
                        <div className="ai-bar h-full w-1/3 rounded-full bg-accent" />
                    </div>
                    <p className="mt-2 text-[12px] text-ink-3">{t('ai.progress.hint')}</p>
                </div>
            ) : null}

            {current && !running ? <p className="text-[13px] font-medium text-ink-2" data-testid="ai-scope-name">{[nameOf(current), current.specialist ? t('ai.specialist', { name: locale === 'ur' ? current.specialist.ur : current.specialist.en }) : null].filter(Boolean).join(' · ')}</p> : null}
            {current && !running ? (
                <AnalysisCard key={current.id} analysis={current} warning={data.ai_warning} languages={data.ai.languages} printLanguage={data.ai.print_language} canReview={data.can.review} canRequest={data.can.request && !noModels} onChange={replace} onAgain={() => void analyse()} />
            ) : null}

            {!current && !running && !noModels ? (
                <div className="flex flex-col gap-4" data-testid="ai-empty">
                    <p className="text-[14px] text-ink-2">{t('ai.empty')}</p>
                    <AiWarningBox warning={data.ai_warning} languages={data.ai.languages} />
                </div>
            ) : null}

            {earlier.length > 0 ? (
                <details className="rounded-xl ring-1 ring-line" data-testid="ai-history">
                    <summary className="cursor-pointer px-4 py-3 text-[13px] font-medium text-ink-2">{t('ai.earlier', { n: earlier.length })}</summary>
                    <ul className="divide-y divide-line">
                        {earlier.map((a) => (
                            <li key={a.id} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-[13px]">
                                <span className="text-ink-2">{[nameOf(a), formatDate(a.created_at, true)].filter(Boolean).join(', ')}</span>
                                {a.confidence ? <ConfidenceBadge label={a.confidence.label} percent={a.confidence.percent} /> : null}
                                {a.status === 'failed' ? <span className="text-danger">{failedBecauseOffline(a) ? t('ai.unavailable') : t('ai.failed.title')}</span> : <ReviewStatus a={a} />}
                                <button type="button" className="ms-auto font-medium text-accent underline" onClick={() => setPickedId(a.id)}>{t('ai.view')}</button>
                            </li>
                        ))}
                    </ul>
                </details>
            ) : null}
        </div>,
        cta,
    );
}

function Unavailable({ icon, title, body, action }: { icon: React.ReactNode; title: string; body: string; action?: React.ReactNode }) {
    return (
        <div className="flex flex-wrap items-center gap-4 rounded-xl bg-warning-soft px-4 py-3" data-testid="ai-unavailable" role="status">
            <span className="text-warning">{icon}</span>
            <div className="min-w-0 flex-1">
                <p className="text-[15px] font-semibold text-ink">{title}</p>
                <p className="text-[13px] text-ink-2">{body}</p>
            </div>
            {action}
        </div>
    );
}
