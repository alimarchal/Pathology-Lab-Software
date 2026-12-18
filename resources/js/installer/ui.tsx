import { useState, type ReactNode } from 'react';
import { AlertTriangle, Check, ChevronLeft, ChevronRight, Copy, Loader2, X } from 'lucide-react';
import { Button } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useT } from './i18n';
import type { Check as CheckT, Status, Task } from './types';
import type { Key } from './strings.en';

export function StatusIcon({ status, className }: { status: Status | 'pending' | 'running' | 'done' | 'warning' | 'failed' | 'skipped'; className?: string }) {
    const base = 'grid size-6 shrink-0 place-items-center rounded-full';
    switch (status) {
        case 'pass':
        case 'done':
            return (
                <span className={cn(base, 'bg-success-soft text-success', className)} aria-hidden>
                    <Check className="size-3.5" strokeWidth={3} />
                </span>
            );
        case 'warn':
        case 'warning':
            return (
                <span className={cn(base, 'bg-warning-soft text-warning', className)} aria-hidden>
                    <AlertTriangle className="size-3.5" />
                </span>
            );
        case 'fail':
        case 'failed':
            return (
                <span className={cn(base, 'bg-danger-soft text-danger', className)} aria-hidden>
                    <X className="size-3.5" strokeWidth={3} />
                </span>
            );
        case 'running':
            return (
                <span className={cn(base, 'text-accent', className)} aria-hidden>
                    <Loader2 className="size-4 animate-spin" />
                </span>
            );
        default:
            return <span className={cn(base, 'border border-line-strong', className)} aria-hidden />;
    }
}

export function Notice({ tone = 'neutral', children, role }: { tone?: 'neutral' | 'warning' | 'danger' | 'success' | 'accent'; children: ReactNode; role?: 'alert' | 'status' }) {
    const tones = { neutral: 'bg-surface-2 text-ink-2', warning: 'bg-warning-soft text-warning', danger: 'bg-danger-soft text-danger', success: 'bg-success-soft text-success', accent: 'bg-accent-soft text-accent' };
    return (
        <div role={role} className={cn('rounded-xl px-4 py-3 text-[13px] leading-relaxed break-words', tones[tone])}>
            {children}
        </div>
    );
}

export function CopyCommand({ text }: { text: string }) {
    const { t } = useT();
    const [done, setDone] = useState(false);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            ta.remove();
        }
        setDone(true);
        setTimeout(() => setDone(false), 1500);
    };
    return (
        <div className="mt-2 flex items-stretch gap-2" dir="ltr">
            <code className="min-w-0 flex-1 overflow-x-auto rounded-lg bg-surface-2 px-3 py-2 font-mono text-[12.5px] whitespace-pre text-ink">{text}</code>
            <Button size="sm" variant="secondary" onClick={copy} icon={done ? <Check className="size-3.5" /> : <Copy className="size-3.5" />} aria-label={t('common.copy')}>
                {done ? t('common.copied') : t('common.copy')}
            </Button>
        </div>
    );
}

export function StepFooter({ onBack, onNext, nextLabel, nextDisabled, busy, extra, hideBack }: { onBack?: () => void; onNext?: () => void; nextLabel?: string; nextDisabled?: boolean; busy?: boolean; extra?: ReactNode; hideBack?: boolean }) {
    const { t } = useT();
    return (
        <div className="mt-8 flex flex-col-reverse gap-3 border-t border-line pt-5 sm:flex-row sm:items-center sm:justify-between">
            <div className="flex">
                {hideBack ? null : (
                    <Button variant="ghost" size="lg" onClick={onBack} disabled={busy} icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} className="w-full sm:w-auto">
                        {t('common.back')}
                    </Button>
                )}
            </div>
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                {extra}
                {onNext ? (
                    <Button variant="primary" size="lg" onClick={onNext} disabled={nextDisabled} loading={busy} className="w-full sm:w-auto" data-testid="next">
                        {nextLabel ?? t('common.next')}
                        <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
                    </Button>
                ) : null}
            </div>
        </div>
    );
}

export function CheckList({ checks, onFix, fixing, groups }: { checks: CheckT[]; onFix?: (fix: string, key: string) => void; fixing?: string | null; groups?: boolean }) {
    const { t } = useT();
    const order = ['php', 'limits', 'files', 'web', 'database', 'system'];
    const by = groups ? order.map((g) => [g, checks.filter((c) => (c.group ?? 'system') === g)] as const).filter(([, c]) => c.length > 0) : ([['', checks]] as const);
    return (
        <div className="flex flex-col gap-5">
            {by.map(([g, list]) => (
                <section key={g} aria-label={g ? t(`req.group.${g}` as Key) : undefined}>
                    {g ? <h3 className="mb-2 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t(`req.group.${g}` as Key)}</h3> : null}
                    <ul className="divide-y divide-line overflow-hidden rounded-xl bg-surface-2/60 ring-1 ring-line">
                        {list.map((c) => (
                            <li key={c.key} className="flex gap-3 px-4 py-3" data-status={c.status} data-check={c.key}>
                                <StatusIcon status={c.status} className="mt-0.5" />
                                <div className="min-w-0 flex-1">
                                    <p className="text-sm font-medium break-words text-ink">
                                        {c.label} <span className="sr-only">: {t(`status.${c.status}` as Key)}</span>
                                    </p>
                                    <p className="text-[13px] break-words text-ink-2">{c.detail}</p>
                                    {c.status !== 'pass' && c.fix ? <p className="mt-1 text-[13px] break-words text-ink-2">{c.fix}</p> : null}
                                    {c.status !== 'pass' && c.fixable && onFix ? (
                                        <Button size="sm" variant="secondary" className="mt-2" loading={fixing === c.key} onClick={() => onFix(c.fixable!, c.key)}>
                                            {t('req.fix_auto')}
                                        </Button>
                                    ) : null}
                                    {c.status !== 'pass' && c.command ? <CopyCommand text={c.command} /> : null}
                                </div>
                                <span className={cn('hidden shrink-0 self-start rounded-full px-2 py-0.5 text-xs font-medium sm:inline', c.status === 'pass' ? 'bg-success-soft text-success' : c.status === 'warn' ? 'bg-warning-soft text-warning' : 'bg-danger-soft text-danger')}>{t(`status.${c.status}` as Key)}</span>
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
        </div>
    );
}

export function TaskList({ tasks, onRetry, busy }: { tasks: Task[]; onRetry?: () => void; busy?: boolean }) {
    const { t } = useT();
    return (
        <ol className="divide-y divide-line overflow-hidden rounded-xl bg-surface-2/60 ring-1 ring-line" aria-live="polite">
            {tasks.map((task) => (
                <li key={task.key} className="flex gap-3 px-4 py-3" data-task={task.key} data-status={task.status}>
                    <StatusIcon status={task.status} className="mt-0.5" />
                    <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium break-words text-ink">
                            {t(`task.${task.key}` as Key)} <span className="sr-only">: {t(`task.status.${task.status}` as Key)}</span>
                        </p>
                        {task.message ? <p className="text-[13px] break-words text-ink-2">{task.message}</p> : null}
                        {task.error ? (
                            <div className="mt-2" role="alert">
                                <Notice tone="danger">{task.error}</Notice>
                                {onRetry ? (
                                    <Button size="sm" variant="secondary" className="mt-2" onClick={onRetry} loading={busy}>
                                        {t('common.retry')}
                                    </Button>
                                ) : null}
                            </div>
                        ) : null}
                    </div>
                    {task.ms !== null ? <span className="shrink-0 text-xs text-ink-3 tabular-nums">{t('common.ms', { n: task.ms })}</span> : null}
                </li>
            ))}
        </ol>
    );
}

export function PageTitle({ title, lead }: { title: string; lead?: string }) {
    return (
        <header className="mb-6">
            <h1 className="text-[26px] leading-9 font-semibold tracking-tight text-ink sm:text-[30px]" tabIndex={-1} id="step-title">
                {title}
            </h1>
            {lead ? <p className="mt-2 max-w-[68ch] text-[15px] leading-relaxed text-ink-2">{lead}</p> : null}
        </header>
    );
}

/** 0..4 */
export function passwordScore(pw: string, min: number): number {
    if (pw === '') return 0;
    let s = 0;
    if (pw.length >= min) s++;
    if (/[a-z]/.test(pw) && /[A-Z]/.test(pw)) s++;
    if (/\d/.test(pw)) s++;
    if (/[^A-Za-z0-9]/.test(pw) || pw.length >= min + 6) s++;
    return pw.length < min ? Math.min(s, 1) : s;
}

export function PasswordMeter({ password, min }: { password: string; min: number }) {
    const { t } = useT();
    const score = passwordScore(password, min);
    const labels: Key[] = ['co.pw.weak', 'co.pw.weak', 'co.pw.fair', 'co.pw.good', 'co.pw.strong'];
    const colours = ['bg-line-strong', 'bg-danger-solid', 'bg-warning', 'bg-accent-solid', 'bg-success'];
    return (
        <div className="mt-1" aria-live="polite">
            <div className="flex gap-1" aria-hidden>
                {[1, 2, 3, 4].map((i) => (
                    <span key={i} className={cn('h-1.5 flex-1 rounded-full', i <= score ? colours[score] : 'bg-active')} />
                ))}
            </div>
            {password !== '' ? <p className="mt-1 text-xs text-ink-3">{t(labels[score] ?? 'co.pw.weak')}</p> : null}
        </div>
    );
}
