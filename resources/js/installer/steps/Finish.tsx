import { useState } from 'react';
import { Download, LogIn, Printer } from 'lucide-react';
import { Button } from '@/components/ui';
import { ApiError, post } from '../api';
import { useT } from '../i18n';
import type { Summary, Task } from '../types';
import { CheckList, Notice, PageTitle, StepFooter, TaskList } from '../ui';
import type { StepProps } from './shared';
import { runGroup } from './Install';

function Row({ k, v }: { k: string; v: React.ReactNode }) {
    return (
        <div className="flex flex-col gap-0.5 py-2.5 sm:flex-row sm:gap-6">
            <dt className="w-40 shrink-0 text-[13px] text-ink-3">{k}</dt>
            <dd className="min-w-0 text-sm font-medium break-words text-ink">{v}</dd>
        </div>
    );
}

function fallbackSummary(s: StepProps['s']): Summary {
    const c = s.company;
    const db = s.database?.saved;
    return {
        application: 'Pathology Lab ERP', version: s.version, installed_at: new Date().toISOString(),
        company: { name: c?.name ?? null, short_code: c?.short_code ?? null, country: c?.country ?? null, timezone: c?.timezone ?? null, currency: c?.currency ?? null, branch: `${c?.branch_name ?? 'Main Branch'} (${c?.branch_code ?? 'MAIN'})` },
        owner: { name: c?.owner_name ?? null, email: c?.owner_email ?? null, password: '' },
        login_url: '/login', app_url: window.location.origin, environment: s.environment?.app_env ?? null,
        database: { host: db?.host ?? null, port: db?.port ?? null, name: db?.database ?? null, server: s.database?.server_version ?? null },
        terms: s.terms ? { version: s.terms.version, accepted_by: s.terms.name, accepted_at: new Date().toISOString() } : null,
        integrations: { ...(s.integrations ?? { storage: 'local', mail: 'log', whatsapp: 'off', ai: 'off' }) }, demo: false,
        checks: s.verification ?? [], next_steps: ['Start the queue worker: php artisan queue:work --tries=3 --max-time=3600', 'Add the scheduler to cron: * * * * * php artisan schedule:run', 'Back up the database nightly and keep a safe copy of .env, above all APP_KEY.', 'Every reference range must be signed off by a pathologist before clinical use.'],
    };
}

export default function Finish({ s, go, prev }: StepProps) {
    const { t } = useT();
    const [tasks, setTasks] = useState<Task[]>(s.tasks!.finish);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | null>(null);
    const [summary, setSummary] = useState<Summary | null>(null);
    const c = s.company;
    const i = s.integrations!;
    const failed = tasks.some((x) => x.status === 'failed');

    const finish = async () => {
        setBusy(true);
        setErr(null);
        try {
            const r = await runGroup('finish', setTasks, () => false);
            if (r.summary) setSummary(r.summary);
        } catch (x) {
            if (x instanceof ApiError && x.status === 404 && tasks.some((k) => k.key === 'environment' && k.status === 'done')) {
                // The server locked the installer but the answer was lost (`php artisan serve` restarts itself when .env changes). The
                // installation is complete; show what this page knows (the full summary only ever exists in the lock response).
                setSummary(fallbackSummary(s));
            } else {
                setErr(x instanceof ApiError ? x.message : t('common.error.generic'));
            }
        } finally {
            setBusy(false);
        }
    };

    const retry = async () => {
        await post('tasks/finish/retry');
        await finish();
    };

    const exportSettings = () => {
        if (!summary) return;
        const blob = new Blob([JSON.stringify(summary, null, 2)], { type: 'application/json' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'installation-settings.json';
        a.click();
        URL.revokeObjectURL(a.href);
    };

    if (summary) {
        const when = new Date(summary.installed_at).toLocaleString();
        return (
            <div data-testid="done">
                <div className="print:hidden">
                    <PageTitle title={t('done.title')} lead={t('done.lead', { name: summary.company.name ?? '' })} />
                    <div className="mb-6 flex flex-col gap-3 sm:flex-row">
                        <a href="/login" className="inline-flex h-11 items-center justify-center gap-2 rounded-[10px] bg-accent-solid px-5 text-[15px] font-medium text-white shadow-sm hover:brightness-110" data-testid="open-login">
                            <LogIn className="size-4" aria-hidden /> {t('done.login')}
                        </a>
                        <Button size="lg" onClick={() => window.print()} icon={<Printer className="size-4" aria-hidden />}>
                            {t('done.print')}
                        </Button>
                        <Button size="lg" onClick={exportSettings} icon={<Download className="size-4" aria-hidden />}>
                            {t('done.export')}
                        </Button>
                    </div>
                </div>
                <section aria-labelledby="sum-h" className="rounded-2xl bg-surface-2/60 p-5 ring-1 ring-line print:bg-white print:p-0 print:ring-0">
                    <h2 id="sum-h" className="text-[17px] font-semibold text-ink">{t('done.summary')}</h2>
                    <p className="mb-2 text-[13px] text-ink-3">{t('done.no_passwords')}</p>
                    <dl className="divide-y divide-line">
                        <Row k={t('fin.company')} v={`${summary.company.name} · ${summary.company.branch}`} />
                        <Row k={t('co.country')} v={`${summary.company.country} · ${summary.company.timezone} · ${summary.company.currency}`} />
                        <Row k={t('fin.owner')} v={`${summary.owner.name} · ${summary.owner.email}`} />
                        <Row k={t('done.app_url')} v={<span dir="ltr" className="ltr-iso">{summary.app_url}</span>} />
                        <Row k={t('fin.database')} v={<span dir="ltr" className="ltr-iso">{`${summary.database.name} @ ${summary.database.host}:${summary.database.port} (PostgreSQL ${summary.database.server})`}</span>} />
                        <Row k={t('fin.terms')} v={summary.terms ? `${summary.terms.version} · ${summary.terms.accepted_by} · ${new Date(summary.terms.accepted_at).toLocaleString()}` : '-'} />
                        <Row k={t('fin.integrations')} v={`${t('int.storage')}: ${summary.integrations.storage} · ${t('int.mail')}: ${summary.integrations.mail} · WhatsApp: ${summary.integrations.whatsapp} · AI: ${summary.integrations.ai}`} />
                        <Row k={t('done.version')} v={`${summary.version} · ${t('done.installed_at')} ${when}`} />
                        <Row k={t('done.env')} v={summary.environment} />
                    </dl>
                </section>
                <section className="mt-6" aria-labelledby="next-h">
                    <h2 id="next-h" className="mb-2 text-[17px] font-semibold text-ink">{t('done.next')}</h2>
                    <ul className="flex flex-col gap-2 text-sm text-ink-2" dir="ltr">
                        {summary.next_steps.map((n) => (
                            <li key={n} className="flex gap-3"><span className="mt-2 size-1.5 shrink-0 rounded-full bg-accent-solid" aria-hidden /><span className="min-w-0 break-words">{n}</span></li>
                        ))}
                    </ul>
                </section>
                <section className="mt-6" aria-labelledby="chk-h">
                    <h2 id="chk-h" className="mb-2 text-[17px] font-semibold text-ink">{t('done.checks')}</h2>
                    <CheckList checks={summary.checks} />
                </section>
            </div>
        );
    }

    const started = tasks.some((x) => x.status !== 'pending');
    return (
        <div>
            <PageTitle title={t('fin.title')} lead={t('fin.lead')} />
            <dl className="divide-y divide-line rounded-2xl bg-surface-2/60 px-5 ring-1 ring-line">
                <Row k={t('fin.company')} v={c?.name} />
                <Row k={t('fin.owner')} v={`${c?.owner_name ?? ''} · ${c?.owner_email ?? ''}`} />
                <Row k={t('fin.database')} v={<span dir="ltr" className="ltr-iso">{`${s.database?.saved?.database} @ ${s.database?.saved?.host}`}</span>} />
                <Row k={t('fin.terms')} v={`${s.terms?.version} · ${t('terms.accepted', { name: s.terms?.name ?? '' })}`} />
                <Row k={t('fin.branding')} v={s.branding?.skipped === false ? t('fin.branding.custom') : t('fin.branding.default')} />
                <Row k={t('fin.integrations')} v={`${t('int.storage')}: ${i.storage === 's3' ? 'S3' : t('int.local')} · ${t('int.mail')}: ${i.mail === 'smtp' ? 'SMTP' : t('int.log')} · WhatsApp: ${i.whatsapp === 'cloud' ? 'Cloud API' : t('int.off')} · AI: ${i.ai === 'off' ? t('int.off') : i.ai}`} />
                <Row k={t('fin.demo')} v={s.options?.demo ? t('fin.yes') : t('fin.no')} />
            </dl>
            {started ? <div className="mt-5"><TaskList tasks={tasks} onRetry={() => void retry()} busy={busy} /></div> : null}
            <div className="mt-4"><Notice>{t('fin.lock_note')}</Notice></div>
            {failed ? <div className="mt-4"><Notice tone="danger" role="alert">{t('inst.failed')}</Notice></div> : null}
            {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
            <StepFooter onBack={() => prev && go(prev)} onNext={() => void finish()} nextLabel={busy ? t('fin.running') : t('fin.finish')} busy={busy} nextDisabled={failed} />
        </div>
    );
}
