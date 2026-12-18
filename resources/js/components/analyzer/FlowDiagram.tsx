import { Fragment } from 'react';
import { Cable, CircleCheck, CircleDashed, CircleX, ClipboardList, FlaskConical, FolderInput, ListChecks, Network, Server, TriangleAlert, Usb } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

export interface FlowStep { key: string; kind: string; title: string; values: Array<{ label: string; value: string }>; checks: string[] }
export interface FlowCheck { key: string; status: 'ok' | 'warn' | 'fail'; title: string; fix: string | null }
export type StepStatus = 'ok' | 'warn' | 'fail' | 'unknown';

const ICONS: Record<string, typeof Server> = { analyzer: FlaskConical, cable: Cable, network: Network, gateway: Usb, folder: FolderInput, lis: Server, mapping: ListChecks, sheet: ClipboardList };

/** One step is as bad as its worst check; a step with no check of its own stays "not tested". */
export function stepStatus(step: FlowStep, checks: FlowCheck[] | null): StepStatus {
    if (!checks) return 'unknown';
    const mine = checks.filter((c) => step.checks.includes(c.key));
    if (mine.length === 0) return 'unknown';
    if (mine.some((c) => c.status === 'fail')) return 'fail';
    if (mine.some((c) => c.status === 'warn')) return 'warn';
    return 'ok';
}

const TONE: Record<StepStatus, string> = {
    ok: 'border-success bg-success-soft',
    warn: 'border-warning bg-warning-soft',
    fail: 'border-danger bg-danger-soft',
    unknown: 'border-line bg-surface',
};

function StatusMark({ status }: { status: StepStatus }) {
    const { t } = useI18n();
    const Icon = status === 'ok' ? CircleCheck : status === 'fail' ? CircleX : status === 'warn' ? TriangleAlert : CircleDashed;
    const color = status === 'ok' ? 'text-success' : status === 'fail' ? 'text-danger' : status === 'warn' ? 'text-warning' : 'text-ink-3';
    return (
        <span className={cn('inline-flex items-center gap-1 text-[12px] font-semibold', color)} data-testid={`flow-status-${status}`}>
            <Icon className="size-4" aria-hidden />
            {t(`mc.st.${status}` as 'mc.st.ok')}
        </span>
    );
}

function Arrow() {
    return (
        <svg className="mx-1 hidden h-6 w-7 shrink-0 text-ink-3 sm:block rtl:rotate-180" viewBox="0 0 28 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden>
            <path d="M3 12h20M16 5l7 7-7 7" />
        </svg>
    );
}

/**
 * The connection as a flow of steps: [Analyzer] -> cable / network -> [serial bridge] -> [LIS listener] -> [mapping] -> [result sheet].
 * Each step lists the exact values to type, and (after "Test connection") a green / amber / red mark. Plain SVG + Tailwind, works offline,
 * wraps on narrow screens, and prints in black and white because the status is also written as a word.
 */
export function FlowDiagram({ steps, checks }: { steps: FlowStep[]; checks: FlowCheck[] | null }) {
    const { t } = useI18n();
    return (
        <ol className="flex flex-wrap items-stretch gap-y-4" data-testid="flow-diagram" aria-label={t('mc.flow')}>
            {steps.map((s, i) => {
                const Icon = ICONS[s.kind] ?? Server;
                const status = stepStatus(s, checks);
                return (
                    <Fragment key={s.key}>
                        <li className="flex min-w-0 items-center" data-testid={`flow-step-${s.key}`}>
                            <div className={cn('flex w-full min-w-[200px] max-w-[260px] flex-col gap-2 rounded-xl border-2 p-3 sm:w-[236px]', TONE[status])}>
                                <div className="flex items-start justify-between gap-2">
                                    <span className="flex min-w-0 items-center gap-2 text-[14px] font-semibold text-ink"><Icon className="size-5 shrink-0 text-accent" aria-hidden /><span className="min-w-0 break-words">{s.title}</span></span>
                                </div>
                                <p className="text-[12px] text-ink-2">{t('mc.flowOf', { n: i + 1, total: steps.length })}</p>
                                <dl className="flex flex-col gap-1.5 text-[13px]">
                                    {s.values.map((v) => (
                                        <div key={v.label}>
                                            <dt className="text-[12px] text-ink-2">{v.label}</dt>
                                            <dd className="ltr-iso break-words font-medium text-ink [overflow-wrap:anywhere]">{v.value}</dd>
                                        </div>
                                    ))}
                                </dl>
                                <StatusMark status={status} />
                            </div>
                            {i < steps.length - 1 ? <Arrow /> : null}
                        </li>
                    </Fragment>
                );
            })}
        </ol>
    );
}
