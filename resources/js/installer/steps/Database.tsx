import { useState, type FormEvent } from 'react';
import { Input } from '@/components/ui';
import { Button } from '@/components/ui';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Check, Payload } from '../types';
import { CheckList, CopyCommand, Notice, PageTitle, StepFooter } from '../ui';
import type { StepProps } from './shared';

interface Probe {
    ok: boolean;
    state: 'ready' | 'missing_database' | 'failed';
    can_create: boolean;
    checks: Check[];
    server_version: string | null;
    error: string | null;
}

export default function Database({ s, merge, go, prev, next }: StepProps) {
    const { t } = useT();
    const db = s.database!;
    const saved = db.saved;
    const [f, setF] = useState({ host: saved?.host ?? db.defaults.host, port: String(saved?.port ?? db.defaults.port), database: saved?.database ?? db.defaults.database, username: saved?.username ?? db.defaults.username, password: '' });
    const [probe, setProbe] = useState<Probe | null>(null);
    const [busy, setBusy] = useState<'test' | 'create' | 'save' | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string[]>>({});

    const body = (extra: Record<string, unknown> = {}) => ({ ...f, port: Number(f.port), ...extra });

    const send = async (kind: 'test' | 'create' | 'save') => {
        setBusy(kind);
        setErr(null);
        setErrors({});
        try {
            const r = await post<Payload & { probe: Probe; saved: boolean }>('database', body({ save: kind !== 'test', create: kind === 'create' }));
            setProbe(r.probe);
            merge(r);
            if (r.saved && kind !== 'test') {
                setF((x) => ({ ...x, password: '' }));
                if (next) go(next);
            }
        } catch (x) {
            if (x instanceof ApiError) {
                setErr(x.message);
                setErrors(x.errors);
            } else setErr(t('common.error.generic'));
        } finally {
            setBusy(null);
        }
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        void send('test');
    };
    const set = (k: keyof typeof f) => (e: React.ChangeEvent<HTMLInputElement>) => setF((x) => ({ ...x, [k]: e.target.value }));
    const manual = `createdb -E UTF8 -T template0 -O ${f.username || 'lab'} ${f.database || 'pathlab'}`;

    return (
        <div>
            <PageTitle title={t('db.title')} lead={t('db.lead')} />
            {saved ? <div className="mb-4"><Notice tone="accent">{t('db.saved_note', { host: saved.host, name: saved.database })}</Notice></div> : null}
            <form onSubmit={submit} className="grid grid-cols-1 gap-4 sm:grid-cols-6" autoComplete="off">
                <div className="sm:col-span-4">
                    <Input label={t('db.host')} value={f.host} onChange={set('host')} required autoComplete="off" spellCheck={false} dir="ltr" error={errors.host?.[0]} />
                </div>
                <div className="sm:col-span-2">
                    <Input label={t('db.port')} value={f.port} onChange={set('port')} required inputMode="numeric" dir="ltr" error={errors.port?.[0]} />
                </div>
                <div className="sm:col-span-6">
                    <Input label={t('db.name')} value={f.database} onChange={set('database')} required autoComplete="off" spellCheck={false} dir="ltr" error={errors.database?.[0]} />
                </div>
                <div className="sm:col-span-3">
                    <Input label={t('db.user')} value={f.username} onChange={set('username')} required autoComplete="off" spellCheck={false} dir="ltr" error={errors.username?.[0]} />
                </div>
                <div className="sm:col-span-3">
                    <Input label={t('db.password')} type="password" value={f.password} onChange={set('password')} placeholder={saved?.has_password ? t('db.password.saved') : ''} hint={t('db.password.hint')} autoComplete="new-password" dir="ltr" error={errors.password?.[0]} />
                </div>
                <div className="sm:col-span-6">
                    <Button type="submit" variant="secondary" size="lg" loading={busy === 'test'} className="w-full sm:w-auto" data-testid="db-test">
                        {busy === 'test' ? t('db.testing') : t('db.test')}
                    </Button>
                </div>
            </form>

            {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}

            {probe ? (
                <section className="mt-6" aria-labelledby="db-report" data-testid="db-report">
                    <h2 id="db-report" className="mb-2 text-[15px] font-semibold text-ink">
                        {t('db.result')}
                        {probe.server_version ? <span className="ms-2 text-xs font-normal text-ink-3">{t('db.version', { v: probe.server_version })}</span> : null}
                    </h2>
                    <CheckList checks={probe.checks} />
                    {probe.state === 'missing_database' ? (
                        <div className="mt-4">
                            {probe.can_create ? (
                                <>
                                    <p className="mb-2 text-[13px] text-ink-2">{t('db.create.hint')}</p>
                                    <Button variant="primary" size="lg" loading={busy === 'create'} onClick={() => void send('create')} data-testid="db-create">
                                        {t('db.create')}
                                    </Button>
                                </>
                            ) : (
                                <>
                                    <p className="text-[13px] text-ink-2">{t('db.manual_create')}</p>
                                    <CopyCommand text={manual} />
                                </>
                            )}
                        </div>
                    ) : null}
                    {probe.ok ? <div className="mt-4"><Notice tone="success" role="status">{t('db.ok')}</Notice></div> : null}
                </section>
            ) : null}

            <StepFooter onBack={() => prev && go(prev)} onNext={() => void send('save')} nextLabel={t('db.save')} busy={busy === 'save'} nextDisabled={busy !== null} />
        </div>
    );
}
