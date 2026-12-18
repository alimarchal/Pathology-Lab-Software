import { useMemo, useState, type ChangeEvent } from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { Checkbox, Input, Select, Textarea } from '@/components/ui';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Payload, Task } from '../types';
import { Notice, PageTitle, PasswordMeter, StepFooter, TaskList, passwordScore } from '../ui';
import type { StepProps } from './shared';
import { runGroup } from './Install';

const COUNTRIES = ['PK', 'IN', 'BD', 'AF', 'AE', 'SA', 'QA', 'KW', 'OM', 'BH', 'GB', 'US', 'CA', 'AU', 'TR', 'EG', 'NG', 'KE', 'ZA', 'MY', 'ID', 'LK', 'NP', 'DE', 'FR'];
const CURRENCIES = ['PKR', 'INR', 'BDT', 'AFN', 'AED', 'SAR', 'QAR', 'KWD', 'OMR', 'BHD', 'GBP', 'USD', 'CAD', 'AUD', 'EUR', 'TRY', 'EGP', 'NGN', 'KES', 'ZAR', 'MYR', 'IDR', 'LKR', 'NPR'];

function names(type: 'region' | 'currency', codes: string[], locale: string): { value: string; label: string }[] {
    let dn: Intl.DisplayNames | null = null;
    try {
        dn = new Intl.DisplayNames([locale], { type });
    } catch {
        dn = null;
    }
    return codes.map((c) => ({ value: c, label: `${dn?.of(c) ?? c} (${c})` }));
}

const emailOk = (v: string) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v);

export default function Company({ s, merge, go, prev, next }: StepProps) {
    const { t, locale } = useT();
    const c = s.company ?? null;
    const d = s.defaults!;
    const done = s.done.includes('company');
    const demo = Boolean(c?.demo);
    const [f, setF] = useState({
        name: c?.name ?? '', legal_name: c?.legal_name ?? '', short_code: c?.short_code ?? '', phone: c?.phone ?? '', email: c?.email ?? '', address: c?.address ?? '', city: c?.city ?? '',
        country: c?.country ?? d.country, timezone: c?.timezone ?? d.timezone, currency: c?.currency ?? d.currency, ntn: c?.ntn ?? '',
        branch_name: c?.branch_name ?? d.branch_name, branch_code: c?.branch_code ?? d.branch_code,
        owner_name: c?.owner_name ?? '', owner_email: c?.owner_email ?? '', owner_phone: c?.owner_phone ?? '', owner_password: '', owner_password_confirmation: '',
    });
    // ON by default for a production install (the server decides); the lab can change it later in Settings > Clinical sign-off
    const [blockRanges, setBlockRanges] = useState<boolean>(c?.block_unreviewed_ranges ?? d.block_unreviewed_ranges ?? false);
    const [show, setShow] = useState(false);
    const [touched, setTouched] = useState(false);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [tasks, setTasks] = useState<Task[] | null>(c?.id && !done ? s.tasks!.provision : null);
    const [phase, setPhase] = useState<'form' | 'provision'>(c?.id && !done && s.tasks!.provision.some((x) => x.status !== 'pending') ? 'provision' : 'form');

    const countries = useMemo(() => names('region', COUNTRIES, locale), [locale]);
    const currencies = useMemo(() => names('currency', CURRENCIES, locale), [locale]);
    const zones = useMemo(() => d.timezones.map((z) => ({ value: z, label: z })), [d.timezones]);
    const editing = Boolean(c?.id) && !demo;
    const set = (k: keyof typeof f) => (e: ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => setF((x) => ({ ...x, [k]: e.target.value }));

    const req = (k: keyof typeof f, v = f[k]) => (touched && String(v).trim() === '' ? t('co.err.required') : errors[k]?.[0]);
    const pwRequired = !editing;
    const pwErr = touched && pwRequired && f.owner_password === '' ? t('co.err.required') : errors.owner_password?.[0];
    const mismatch = f.owner_password !== f.owner_password_confirmation ? t('co.pw.mismatch') : undefined;
    const valid = f.name.trim() && f.phone.trim() && f.email.trim() && emailOk(f.email) && f.address.trim() && f.city.trim() && f.owner_name.trim() && emailOk(f.owner_email) && f.owner_phone.trim()
        && (editing && f.owner_password === '' ? true : passwordScore(f.owner_password, d.password_min) >= 3 && !mismatch);

    const provision = async () => {
        setPhase('provision');
        setTasks(s.tasks!.provision);
        const r = await runGroup('provision', setTasks, () => false);
        merge((await post<Payload>('options', {})) as Payload);
        return r;
    };

    const submit = async () => {
        setTouched(true);
        if (!valid) {
            document.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
            return;
        }
        setBusy(true);
        setErr(null);
        setErrors({});
        try {
            if (!demo) {
                const p = await post<Payload>('company', { ...f, owner_password: f.owner_password || undefined, owner_password_confirmation: f.owner_password_confirmation || undefined, block_unreviewed_ranges: blockRanges });
                merge(p);
            }
            await provision();
        } catch (x) {
            if (x instanceof ApiError) {
                setErr(x.message);
                setErrors(x.errors);
                setPhase('form');
            } else setErr(t('common.error.generic'));
        } finally {
            setBusy(false);
        }
    };

    const retry = async () => {
        await post('tasks/provision/retry');
        void submit();
    };

    if (done && c) {
        return (
            <div>
                <PageTitle title={t('co.title')} />
                <Notice tone="success" role="status">{t('co.done')}</Notice>
                <dl className="mt-4 grid grid-cols-1 gap-x-8 gap-y-3 rounded-2xl bg-surface-2/60 p-5 text-sm ring-1 ring-line sm:grid-cols-2">
                    {[[t('co.name'), c.name], [t('co.owner.name'), c.owner_name], [t('co.owner.email'), c.owner_email], [t('co.timezone'), c.timezone]].map(([k, v]) => (
                        <div key={k}>
                            <dt className="text-xs text-ink-3">{k}</dt>
                            <dd className="font-medium break-words text-ink">{v}</dd>
                        </div>
                    ))}
                </dl>
                <StepFooter onBack={() => prev && go(prev)} onNext={() => next && go(next)} />
            </div>
        );
    }

    if (phase === 'provision' && tasks) {
        const failed = tasks.some((x) => x.status === 'failed');
        return (
            <div>
                <PageTitle title={t('co.title')} lead={t('co.progress')} />
                <TaskList tasks={tasks} onRetry={() => void retry()} busy={busy} />
                {failed ? <div className="mt-4"><Notice tone="danger" role="alert">{t('inst.failed')}</Notice></div> : null}
                <StepFooter hideBack busy={busy} />
            </div>
        );
    }

    return (
        <div>
            <PageTitle title={t('co.title')} lead={t('co.lead')} />
            {demo ? (
                <>
                    <Notice tone="warning">{t('co.demo')}</Notice>
                    <StepFooter onBack={() => prev && go(prev)} onNext={() => void submit()} nextLabel={t('co.demo.go')} busy={busy} />
                </>
            ) : (
                <form onSubmit={(e) => { e.preventDefault(); void submit(); }} noValidate>
                    <Section title={t('co.section.lab')}>
                        <Input label={t('co.name')} value={f.name} onChange={set('name')} required error={req('name')} autoComplete="organization" maxLength={150} />
                        <Input label={t('co.legal')} hint={t('co.legal.hint')} value={f.legal_name} onChange={set('legal_name')} maxLength={200} error={errors.legal_name?.[0]} />
                        <Input label={t('co.phone')} value={f.phone} onChange={set('phone')} required type="tel" autoComplete="tel" error={req('phone')} dir="ltr" />
                        <Input label={t('co.email')} value={f.email} onChange={set('email')} required type="email" autoComplete="email" error={touched && f.email && !emailOk(f.email) ? t('co.err.email') : req('email')} dir="ltr" />
                        <div className="sm:col-span-2">
                            <Textarea label={t('co.address')} value={f.address} onChange={set('address')} required rows={2} error={req('address')} autoComplete="street-address" />
                        </div>
                        <Input label={t('co.code')} hint={t('co.code.hint')} value={f.short_code} onChange={set('short_code')} dir="ltr" error={errors.short_code?.[0]} />
                        <Input label={t('co.ntn')} value={f.ntn} onChange={set('ntn')} maxLength={30} error={errors.ntn?.[0]} dir="ltr" />
                    </Section>
                    <Section title={t('co.section.where')}>
                        <Input label={t('co.city')} value={f.city} onChange={set('city')} required error={req('city')} autoComplete="address-level2" />
                        <Select label={t('co.country')} value={f.country} onChange={set('country')} options={countries} required error={errors.country?.[0]} />
                        <Select label={t('co.timezone')} value={f.timezone} onChange={set('timezone')} options={zones} required error={errors.timezone?.[0]} />
                        <Select label={t('co.currency')} value={f.currency} onChange={set('currency')} options={currencies} required error={errors.currency?.[0]} />
                    </Section>
                    <Section title={t('co.section.branch')}>
                        <Input label={t('co.branch.name')} value={f.branch_name} onChange={set('branch_name')} maxLength={150} error={errors.branch_name?.[0]} />
                        <Input label={t('co.branch.code')} value={f.branch_code} onChange={set('branch_code')} maxLength={20} dir="ltr" error={errors.branch_code?.[0]} />
                    </Section>
                    <Section title={t('co.section.owner')}>
                        <Input label={t('co.owner.name')} value={f.owner_name} onChange={set('owner_name')} required error={req('owner_name')} autoComplete="name" />
                        <Input label={t('co.owner.phone')} value={f.owner_phone} onChange={set('owner_phone')} required type="tel" error={req('owner_phone')} autoComplete="tel" dir="ltr" />
                        <div className="sm:col-span-2">
                            <Input label={t('co.owner.email')} value={f.owner_email} onChange={set('owner_email')} required type="email" autoComplete="username" error={touched && f.owner_email && !emailOk(f.owner_email) ? t('co.err.email') : (req('owner_email') ?? errors.email?.[0])} dir="ltr" />
                        </div>
                        <div>
                            <div className="relative">
                                <Input label={t('co.owner.password')} value={f.owner_password} onChange={set('owner_password')} type={show ? 'text' : 'password'} required={pwRequired} autoComplete="new-password" error={pwErr} hint={editing ? t('co.owner.password.keep') : t('co.pw.rules', { n: d.password_min })} dir="ltr" data-testid="owner-password" />
                                <button type="button" onClick={() => setShow((v) => !v)} className="absolute end-2 top-[30px] grid size-8 place-items-center rounded-lg text-ink-3 hover:bg-hover hover:text-ink" aria-label={show ? t('common.hide') : t('common.show')} aria-pressed={show}>
                                    {show ? <EyeOff className="size-4" aria-hidden /> : <Eye className="size-4" aria-hidden />}
                                </button>
                            </div>
                            <PasswordMeter password={f.owner_password} min={d.password_min} />
                        </div>
                        <Input label={t('co.owner.password2')} value={f.owner_password_confirmation} onChange={set('owner_password_confirmation')} type={show ? 'text' : 'password'} required={pwRequired} autoComplete="new-password" error={f.owner_password_confirmation !== '' || touched ? mismatch : undefined} dir="ltr" data-testid="owner-password2" />
                    </Section>
                    <Section title={t('co.section.clinical')}>
                        <div className="sm:col-span-2">
                            <Checkbox label={t('co.block.label')} hint={t('co.block.hint')} checked={blockRanges} onChange={(e) => setBlockRanges(e.target.checked)} data-testid="block-unreviewed-ranges" />
                        </div>
                    </Section>
                    {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
                    <StepFooter onBack={() => prev && go(prev)} onNext={() => void submit()} nextLabel={editing ? t('co.update') : t('co.create')} busy={busy} />
                </form>
            )}
        </div>
    );
}

function Section({ title, children }: { title: string; children: React.ReactNode }) {
    return (
        <fieldset className="mb-6 min-w-0">
            <legend className="mb-3 text-[17px] font-semibold text-ink">{title}</legend>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">{children}</div>
        </fieldset>
    );
}
