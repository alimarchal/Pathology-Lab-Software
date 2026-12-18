import { useState, type ChangeEvent, type ReactNode } from 'react';
import { Checkbox, Input, Select, Button } from '@/components/ui';
import { cn } from '@/lib/cn';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Payload } from '../types';
import { Notice, PageTitle, StepFooter } from '../ui';

import type { StepProps } from './shared';

function Choice({ legend, value, onChange, options }: { legend: string; value: string; onChange: (v: string) => void; options: { value: string; label: string }[] }) {
    const name = legend;
    return (
        <fieldset className="min-w-0 rounded-2xl bg-surface-2/60 p-4 ring-1 ring-line">
            <legend className="px-1 text-[15px] font-semibold text-ink">{legend}</legend>
            <div className="mt-1 flex flex-col gap-1.5" role="radiogroup">
                {options.map((o) => (
                    <label key={o.value} className={cn('flex min-h-9 cursor-pointer items-center gap-2.5 rounded-lg px-2 text-sm text-ink has-[:focus-visible]:shadow-[var(--ring)]', value === o.value && 'bg-accent-soft')}>
                        <input type="radio" name={name} value={o.value} checked={value === o.value} onChange={() => onChange(o.value)} className="size-4 accent-[var(--accent)]" />
                        {o.label}
                    </label>
                ))}
            </div>
        </fieldset>
    );
}

function Grid({ children }: { children: ReactNode }) {
    return <div className="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">{children}</div>;
}

export default function Integrations({ merge, go, prev, next, s }: StepProps) {
    const { t } = useT();
    const [f, setF] = useState({
        storage: 'local', aws_key: '', aws_secret: '', aws_region: 'us-east-1', aws_bucket: '', aws_endpoint: '', aws_path_style: false,
        mail: 'log', smtp_host: '', smtp_port: '587', smtp_username: '', smtp_password: '', smtp_encryption: 'tls', mail_from_address: s.company?.email ?? '', mail_from_name: s.company?.name ?? '',
        whatsapp: 'off', wa_phone_number_id: '', wa_business_account_id: '', wa_access_token: '', wa_app_secret: '',
        ai: 'off', ai_key: '',
    });
    const [busy, setBusy] = useState<'save' | 'skip' | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const set = (k: keyof typeof f) => (e: ChangeEvent<HTMLInputElement | HTMLSelectElement>) => setF((x) => ({ ...x, [k]: e.target.value }));
    const e1 = (k: string) => errors[k]?.[0];

    const save = async (skip: boolean) => {
        setBusy(skip ? 'skip' : 'save');
        setErr(null);
        setErrors({});
        try {
            const body = skip ? { skip: true } : { ...f, smtp_port: f.mail === 'smtp' ? Number(f.smtp_port) : undefined, aws_endpoint: f.aws_endpoint || undefined };
            merge(await post<Payload>('integrations', body));
            if (next) go(next);
        } catch (x) {
            if (x instanceof ApiError) {
                setErr(x.message);
                setErrors(x.errors);
            } else setErr(t('common.error.generic'));
        } finally {
            setBusy(null);
        }
    };

    return (
        <div>
            <PageTitle title={t('in.title')} lead={t('in.lead')} />
            <div className="grid gap-4">
                <div>
                    <Choice legend={t('in.storage')} value={f.storage} onChange={(v) => setF((x) => ({ ...x, storage: v }))} options={[{ value: 'local', label: t('in.storage.local') }, { value: 's3', label: t('in.storage.s3') }]} />
                    {f.storage === 's3' ? (
                        <Grid>
                            <Input label={t('in.aws_key')} value={f.aws_key} onChange={set('aws_key')} required autoComplete="off" dir="ltr" error={e1('aws_key')} />
                            <Input label={t('in.aws_secret')} type="password" value={f.aws_secret} onChange={set('aws_secret')} required autoComplete="new-password" dir="ltr" error={e1('aws_secret')} />
                            <Input label={t('in.aws_region')} value={f.aws_region} onChange={set('aws_region')} required dir="ltr" error={e1('aws_region')} />
                            <Input label={t('in.aws_bucket')} value={f.aws_bucket} onChange={set('aws_bucket')} required dir="ltr" error={e1('aws_bucket')} />
                            <Input label={t('in.aws_endpoint')} value={f.aws_endpoint} onChange={set('aws_endpoint')} dir="ltr" error={e1('aws_endpoint')} />
                            <div className="self-end pb-2"><Checkbox label={t('in.aws_path')} checked={f.aws_path_style} onChange={(e) => setF((x) => ({ ...x, aws_path_style: e.target.checked }))} /></div>
                        </Grid>
                    ) : null}
                </div>
                <div>
                    <Choice legend={t('in.mail')} value={f.mail} onChange={(v) => setF((x) => ({ ...x, mail: v }))} options={[{ value: 'log', label: t('in.mail.log') }, { value: 'smtp', label: t('in.mail.smtp') }]} />
                    {f.mail === 'smtp' ? (
                        <Grid>
                            <Input label={t('in.smtp_host')} value={f.smtp_host} onChange={set('smtp_host')} required dir="ltr" error={e1('smtp_host')} />
                            <Input label={t('in.smtp_port')} value={f.smtp_port} onChange={set('smtp_port')} required inputMode="numeric" dir="ltr" error={e1('smtp_port')} />
                            <Input label={t('in.smtp_user')} value={f.smtp_username} onChange={set('smtp_username')} autoComplete="off" dir="ltr" />
                            <Input label={t('in.smtp_pass')} type="password" value={f.smtp_password} onChange={set('smtp_password')} autoComplete="new-password" dir="ltr" />
                            <Select label={t('in.smtp_enc')} value={f.smtp_encryption} onChange={set('smtp_encryption')} options={[{ value: 'tls', label: 'STARTTLS (587)' }, { value: 'ssl', label: 'SSL/TLS (465)' }, { value: 'none', label: 'None' }]} />
                            <Input label={t('in.from_address')} type="email" value={f.mail_from_address} onChange={set('mail_from_address')} dir="ltr" error={e1('mail_from_address')} />
                            <Input label={t('in.from_name')} value={f.mail_from_name} onChange={set('mail_from_name')} />
                        </Grid>
                    ) : null}
                </div>
                <div>
                    <Choice legend={t('in.whatsapp')} value={f.whatsapp} onChange={(v) => setF((x) => ({ ...x, whatsapp: v }))} options={[{ value: 'off', label: t('in.whatsapp.off') }, { value: 'cloud', label: t('in.whatsapp.cloud') }]} />
                    {f.whatsapp === 'cloud' ? (
                        <Grid>
                            <Input label={t('in.wa_phone')} value={f.wa_phone_number_id} onChange={set('wa_phone_number_id')} required dir="ltr" error={e1('wa_phone_number_id')} />
                            <Input label={t('in.wa_business')} value={f.wa_business_account_id} onChange={set('wa_business_account_id')} dir="ltr" />
                            <Input label={t('in.wa_token')} type="password" value={f.wa_access_token} onChange={set('wa_access_token')} required autoComplete="new-password" dir="ltr" error={e1('wa_access_token')} />
                            <Input label={t('in.wa_secret')} type="password" value={f.wa_app_secret} onChange={set('wa_app_secret')} autoComplete="new-password" dir="ltr" />
                        </Grid>
                    ) : null}
                </div>
                <div>
                    <Choice legend={t('in.ai')} value={f.ai} onChange={(v) => setF((x) => ({ ...x, ai: v }))} options={[{ value: 'off', label: t('in.ai.off') }, { value: 'anthropic', label: 'Anthropic (Claude)' }, { value: 'openai', label: 'OpenAI' }, { value: 'gemini', label: 'Google Gemini' }, { value: 'deepseek', label: 'DeepSeek' }]} />
                    {f.ai !== 'off' ? (
                        <Grid>
                            <Input label={t('in.ai_key')} type="password" value={f.ai_key} onChange={set('ai_key')} required autoComplete="new-password" dir="ltr" error={e1('ai_key')} />
                        </Grid>
                    ) : null}
                </div>
                <div>
                    <h2 className="mb-1 text-[15px] font-semibold text-ink">{t('in.analyzer')}</h2>
                    <Notice>{t('in.analyzer.hint')}</Notice>
                </div>
            </div>
            {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
            <StepFooter
                onBack={() => prev && go(prev)}
                onNext={() => void save(false)}
                nextLabel={t('in.save')}
                busy={busy === 'save'}
                extra={
                    <Button variant="ghost" size="lg" onClick={() => void save(true)} loading={busy === 'skip'} className="w-full sm:w-auto" data-testid="skip-integrations">
                        {t('common.skip')}
                    </Button>
                }
            />
        </div>
    );
}
