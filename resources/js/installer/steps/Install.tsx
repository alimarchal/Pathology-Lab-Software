import { useRef, useState } from 'react';
import { Button, Checkbox } from '@/components/ui';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Payload, RunResult, Task } from '../types';
import { CheckList, Notice, PageTitle, StepFooter, TaskList } from '../ui';
import type { StepProps } from './shared';

/** Runs one task group, one request per task, until it is complete or a task fails. */
export async function runGroup(group: 'infra' | 'provision' | 'finish', onTasks: (t: Task[]) => void, shouldStop: () => boolean): Promise<RunResult> {
    let lost = 0;
    for (let i = 0; i < 60; i++) {
        let r: RunResult & Partial<Payload>;
        try {
            r = await post<RunResult & Partial<Payload>>(`tasks/${group}/run`);
        } catch (x) {
            // Changing .env makes `php artisan serve` restart itself and drop the request in flight; every task is saved server-side, so just ask again.
            if (x instanceof ApiError && x.status === 0 && lost++ < 8) {
                await new Promise((res) => setTimeout(res, 2000));
                continue;
            }
            throw x;
        }
        if (r.result) onTasks(r.result.tasks);
        if (r.result.failed || r.result.complete || shouldStop()) return r;
        if (r.result.busy) await new Promise((res) => setTimeout(res, 1200));
    }
    throw new ApiError('The installation is taking unusually long. Reload the page: it resumes where it stopped.', 0);
}

export default function Install({ s, merge, go, prev, next }: StepProps) {
    const { t } = useT();
    const done = s.done.includes('install');
    const [tasks, setTasks] = useState<Task[]>(s.tasks!.infra);
    const [running, setRunning] = useState(false);
    const [err, setErr] = useState<string | null>(null);
    const stop = useRef(false);
    const started = tasks.some((x) => x.status !== 'pending');
    const failed = tasks.some((x) => x.status === 'failed');

    const setOption = async (patch: { demo?: boolean; optimize?: boolean }) => {
        try {
            merge(await post<Payload>('options', patch));
        } catch (x) {
            setErr(x instanceof ApiError ? x.message : t('common.error.generic'));
        }
    };

    const start = async () => {
        setRunning(true);
        setErr(null);
        stop.current = false;
        try {
            const r = await runGroup('infra', setTasks, () => stop.current);
            const fresh = await post<Payload>('options', {}); // refreshes state, verification, "done"
            merge(fresh);
            void r;
        } catch (x) {
            setErr(x instanceof ApiError ? x.message : t('common.error.generic'));
        } finally {
            setRunning(false);
        }
    };

    const retry = async () => {
        setRunning(true);
        try {
            await post('tasks/infra/retry');
        } finally {
            setRunning(false);
        }
        await start();
    };

    const opt = s.options!;
    return (
        <div>
            <PageTitle title={t('inst.title')} lead={t('inst.lead')} />
            {!done ? (
                <div className="mb-5 grid gap-3 rounded-2xl bg-surface-2/60 p-4 ring-1 ring-line">
                    <Checkbox label={t('inst.optimize')} hint={t('inst.optimize.hint')} checked={opt.optimize ?? s.environment?.app_env === 'production'} disabled={running} onChange={(e) => void setOption({ optimize: e.target.checked })} />
                    {opt.demo_available ? <Checkbox label={t('inst.demo')} hint={t('inst.demo.hint')} checked={opt.demo} disabled={running || started} onChange={(e) => void setOption({ demo: e.target.checked })} data-testid="demo" /> : null}
                </div>
            ) : null}

            <TaskList tasks={tasks} onRetry={() => void retry()} busy={running} />

            {failed ? <div className="mt-4"><Notice tone="danger" role="alert">{t('inst.failed')}</Notice></div> : null}
            {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
            {done ? <div className="mt-4"><Notice tone="success" role="status">{t('inst.done')}</Notice></div> : null}

            {done && s.verification ? (
                <section className="mt-6" aria-labelledby="verify-h">
                    <h2 id="verify-h" className="text-[17px] font-semibold text-ink">
                        {t('inst.verify.title')}
                    </h2>
                    <p className="mb-3 text-[13px] text-ink-3">{t('inst.verify.lead')}</p>
                    <CheckList checks={s.verification} />
                </section>
            ) : null}

            <StepFooter
                onBack={() => prev && go(prev)}
                busy={running}
                onNext={done ? () => next && go(next) : undefined}
                extra={
                    !done ? (
                        <Button variant="primary" size="lg" onClick={() => void start()} loading={running} disabled={failed} className="w-full sm:w-auto" data-testid="start-install">
                            {running ? t('inst.running') : started ? t('inst.resume') : t('inst.start')}
                        </Button>
                    ) : undefined
                }
            />
        </div>
    );
}
