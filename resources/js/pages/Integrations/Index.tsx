import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, ChevronRight, Copy, ExternalLink, MessageCircle, RefreshCw, Send } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, EmptyState, Input, Select, Skeleton, Tabs, useToast, type Tone } from '@/components/ui';
import { FormAlert } from '@/components/form';
import { Section, StickyBar, ToggleRow } from '@/components/admin/kit';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

const W = '/settings/integrations/whatsapp';
const MODES = ['off', 'on_release', 'on_release_if_paid'] as const;
type Mode = (typeof MODES)[number];
type Content = 'pdf' | 'link';

interface Rule { mode: Mode; content: Content; copy_referrer: boolean }
interface Check { key: string; label: string; state: 'ok' | 'warn' | 'fail' | 'skip'; detail: string; fix: string | null }
interface Tpl { purpose: string; vars: string[]; header: string | null; text_en: string; text_ur: string; name: string; lang_en: string; lang_ur: string; status_en: string | null; status_ur: string | null; reason_en: string | null }
interface Named { id: string; name: string; rule: Rule | null }
interface Status {
    mode: 'cloud' | 'link'; cloud_active: boolean; connected: boolean | null; missing: string[]; env: Array<{ name: string; set: boolean }>;
    webhook: { url: string; https: boolean };
    settings: { enabled: boolean; default_language: 'en' | 'ur'; daily_cap: number | null; phone_number_id: string | null; effective_cap: number; sent_today: number };
    templates: Tpl[]; checks: Check[]; phone: { display: string | null; verified_name: string | null; quality: string | null } | null; last_check_at: string | null;
    queue: { queued: number; waiting_for_connection: number; oldest_at: string | null; failed_today: number }; opt_outs: number;
    auto_send: { company: Rule; branches: Named[]; departments: Named[] };
}
interface Msg { id: string; direction: 'in' | 'out'; purpose: string; recipient: string; status: string; error: string | null; attempts: number; created_at: string; read_at: string | null }
interface Form { enabled: boolean; default_language: 'en' | 'ur'; daily_cap: string; phone_number_id: string; templates: Record<string, { name: string; en: string; ur: string }> }

const STATE_TONE: Record<Check['state'], Tone> = { ok: 'success', warn: 'warning', fail: 'danger', skip: 'neutral' };
const MSG_TONE: Record<string, Tone> = { queued: 'warning', sent: 'accent', delivered: 'success', read: 'success', failed: 'danger', blocked: 'warning', received: 'neutral' };
const TPL_TONE: Record<string, Tone> = { APPROVED: 'success', PENDING: 'warning', REJECTED: 'danger', PAUSED: 'danger', DISABLED: 'danger', MISSING: 'danger' };

function toForm(s: Status): Form {
    return {
        enabled: s.settings.enabled, default_language: s.settings.default_language, daily_cap: s.settings.daily_cap === null ? '' : String(s.settings.daily_cap), phone_number_id: s.settings.phone_number_id ?? '',
        templates: Object.fromEntries(s.templates.map((x) => [x.purpose, { name: x.name, en: x.lang_en, ur: x.lang_ur }])),
    };
}

export default function IntegrationsIndex() {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const canEdit = can('settings.update');
    const [tab, setTab] = useState<'connection' | 'auto' | 'templates' | 'messages'>('connection');
    const [status, setStatus] = useState<Status | null>(null);
    const [form, setForm] = useState<Form | null>(null);
    const [saved, setSaved] = useState<Form | null>(null);
    const [auto, setAuto] = useState<Status['auto_send'] | null>(null);
    const [autoSaved, setAutoSaved] = useState<string>('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const adopt = useCallback((s: Status) => {
        setStatus(s);
        const f = toForm(s);
        setForm(f);
        setSaved(f);
        setAuto(s.auto_send);
        setAutoSaved(JSON.stringify(s.auto_send));
    }, []);
    useEffect(() => {
        api.get<{ data: Status }>(W).then((r) => adopt(r.data)).catch(() => setError(t('ig.loadError')));
    }, [adopt, t]);

    const dirtyForm = form !== null && JSON.stringify(form) !== JSON.stringify(saved);
    const dirtyAuto = auto !== null && JSON.stringify(auto) !== autoSaved;
    const dirty = dirtyForm || dirtyAuto;

    const run = async (key: string, fn: () => Promise<void>) => {
        setBusy(key);
        setErrors({});
        try {
            await fn();
        } catch (e) {
            if (e instanceof HttpError) {
                setErrors(e.firstErrors);
                toast.error(e.message);
            } else toast.error(t('common.error'));
        } finally {
            setBusy(null);
        }
    };

    const save = () => run('save', async () => {
        if (dirtyForm && form) {
            const r = await api.put<{ data: Status }>(W, { enabled: form.enabled, default_language: form.default_language, daily_cap: form.daily_cap === '' ? null : Number(form.daily_cap), phone_number_id: form.phone_number_id || null, templates: form.templates });
            adopt(r.data);
        }
        if (dirtyAuto && auto) {
            const body = {
                company: auto.company,
                branches: Object.fromEntries(auto.branches.filter((b) => b.rule).map((b) => [b.id, b.rule])),
                departments: Object.fromEntries(auto.departments.filter((d) => d.rule).map((d) => [d.id, d.rule])),
            };
            const r = await api.put<{ data: Status }>(`${W}/auto-send`, body);
            adopt(r.data);
        }
        toast.success(t('ig.saved'));
    });
    const check = () => run('check', async () => {
        const r = await api.post<{ data: Status }>(`${W}/check`);
        setStatus(r.data);
    });

    const tabs = useMemo(() => [
        { key: 'connection' as const, label: t('ig.tab.connection') }, { key: 'auto' as const, label: t('ig.tab.auto') },
        { key: 'templates' as const, label: t('ig.tab.templates') }, { key: 'messages' as const, label: t('ig.tab.messages') },
    ], [t]);

    return (
        <AppLayout title={t('ig.title')}>
            <nav aria-label="Breadcrumb" className="mb-3 flex items-center gap-1.5 text-[13px] text-ink-3">
                <Link href="/settings" className="hover:text-ink">{t('ig.crumb.settings')}</Link>
                <ChevronRight className="size-3.5 rtl:rotate-180" aria-hidden />
                <span className="text-ink-2">{t('ig.title')}</span>
            </nav>
            <p className="mb-5 max-w-3xl text-[15px] text-ink-2">{t('ig.intro')}</p>
            {error ? <FormAlert message={error} /> : null}
            {!status || !form || !auto ? (error ? null : <Skeleton className="h-64 w-full" />) : (
                <div className="flex flex-col gap-5">
                    <StatusBanner status={status} />
                    <div className="no-print"><Tabs items={tabs} value={tab} onChange={setTab} /></div>
                    {!canEdit ? <p className="text-[13px] text-ink-3">{t('ig.readOnly')}</p> : null}
                    {tab === 'connection' ? <ConnectionTab status={status} form={form} setForm={setForm} canEdit={canEdit} busy={busy} onCheck={check} errors={errors} /> : null}
                    {tab === 'auto' ? <AutoTab status={status} auto={auto} setAuto={setAuto} canEdit={canEdit} /> : null}
                    {tab === 'templates' ? <TemplatesTab status={status} form={form} setForm={setForm} canEdit={canEdit} errors={errors} /> : null}
                    {tab === 'messages' ? <MessagesTab canRetry={can('reports.deliver')} /> : null}
                    {canEdit && dirty ? (
                        <StickyBar note={t('ig.unsaved')}>
                            <Button onClick={() => { setForm(saved); setAuto(JSON.parse(autoSaved) as Status['auto_send']); }}>{t('common.cancel')}</Button>
                            <Button variant="primary" loading={busy === 'save'} onClick={() => void save()} data-testid="ig-save">{t('ig.save')}</Button>
                        </StickyBar>
                    ) : null}
                </div>
            )}
        </AppLayout>
    );
}

function StatusBanner({ status }: { status: Status }) {
    const { t } = useI18n();
    const connected = status.cloud_active && status.connected !== false;
    const verified = status.connected === true;
    const tone = connected ? (verified ? 'ok' : 'info') : 'warn';
    const Icon = tone === 'warn' ? AlertTriangle : CheckCircle2;
    return (
        <div className="flex flex-col gap-3" data-testid="ig-banner">
            <div className={`flex items-start gap-3 rounded-2xl p-4 ${tone === 'warn' ? 'bg-warning-soft' : tone === 'ok' ? 'bg-success-soft' : 'bg-accent-soft'}`}>
                <Icon className={`mt-0.5 size-5 shrink-0 ${tone === 'warn' ? 'text-warning' : tone === 'ok' ? 'text-success' : 'text-accent'}`} aria-hidden />
                <div className="min-w-0">
                    <p className="text-[15px] font-semibold text-ink" data-testid="ig-status">{connected ? t('ig.status.connected') : t('ig.status.notConnected')}</p>
                    <p className="text-[13px] text-ink-2">{connected ? (verified ? t('ig.status.connectedHint') : t('ig.status.unverified')) : t('ig.status.notConnectedHint')}</p>
                    {status.missing.length > 0 ? <p className="mt-1 text-[13px] font-medium text-ink"><bdi>{t('ig.env.missingLine', { list: status.missing.join(', ') })}</bdi></p> : null}
                </div>
            </div>
            {status.queue.waiting_for_connection > 0 || (status.queue.queued > 0 && !status.cloud_active) ? (
                <p role="status" className="flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-[13px] text-ink"><AlertTriangle className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />{t('ig.status.offline', { n: status.queue.queued })}</p>
            ) : null}
            {status.queue.failed_today > 0 ? <p role="status" className="rounded-xl bg-danger-soft px-4 py-3 text-[13px] text-danger">{t('ig.status.failedToday', { n: status.queue.failed_today })}</p> : null}
        </div>
    );
}

function ConnectionTab({ status, form, setForm, canEdit, busy, onCheck, errors }: { status: Status; form: Form; setForm: (f: Form) => void; canEdit: boolean; busy: string | null; onCheck: () => void; errors: Record<string, string> }) {
    const { t } = useI18n();
    const toast = useToast();
    const copy = async (v: string) => {
        try {
            await navigator.clipboard.writeText(v);
            toast.success(t('ig.copied'));
        } catch {
            /* clipboard blocked */
        }
    };
    const usage = status.settings.effective_cap > 0 ? t('ig.usage', { sent: status.settings.sent_today, cap: status.settings.effective_cap }) : t('ig.usageUnlimited', { sent: status.settings.sent_today });
    return (
        <div className="grid grid-cols-1 gap-5 xl:grid-cols-2">
            <Section title={t('ig.env.title')} hint={t('ig.env.hint')} action={canEdit ? <Button size="sm" icon={<RefreshCw className="size-4" aria-hidden />} loading={busy === 'check'} onClick={onCheck} data-testid="ig-check">{busy === 'check' ? t('ig.checking') : t('ig.check')}</Button> : undefined}>
                <ul className="divide-y divide-[var(--border)]">
                    {status.env.map((e) => (
                        <li key={e.name} className="flex items-center justify-between gap-3 py-2.5">
                            <code className="text-[13px] text-ink" dir="ltr">{e.name}</code>
                            <Badge tone={e.set ? 'success' : 'danger'} dot>{e.set ? t('ig.env.set') : t('ig.env.missing')}</Badge>
                        </li>
                    ))}
                </ul>
                <p className="mt-3 text-[13px] text-ink-3">{status.last_check_at ? t('ig.lastCheck', { when: formatDate(status.last_check_at, true) }) : t('ig.neverChecked')}</p>
                {status.phone?.display ? <p className="mt-1 text-[13px] text-ink-2"><bdi>{status.phone.display}</bdi> · {status.phone.verified_name} · {status.phone.quality}</p> : null}
            </Section>

            <Section title={t('ig.webhook.title')} hint={t('ig.webhook.hint')}>
                <div className="flex items-end gap-2">
                    <div className="min-w-0 flex-1"><Input label={t('ig.webhook.url')} value={status.webhook.url} readOnly dir="ltr" onFocus={(e) => e.currentTarget.select()} /></div>
                    <Button icon={<Copy className="size-4" aria-hidden />} onClick={() => void copy(status.webhook.url)}>{t('ig.copy')}</Button>
                </div>
                {!status.webhook.https ? <p className="mt-2 text-[13px] text-warning">{t('ig.webhook.https')}</p> : null}
            </Section>

            <Section title={t('ig.checks.title')}>
                {status.checks.length === 0 ? <p className="text-[13px] text-ink-3">{t('ig.checks.none')}</p> : (
                    <ul className="flex flex-col gap-2.5" data-testid="ig-checks">
                        {status.checks.map((c) => (
                            <li key={c.key} className="flex items-start gap-3">
                                <span className="mt-0.5 w-20 shrink-0"><Badge tone={STATE_TONE[c.state]}>{t(`ig.state.${c.state}` as MessageKey)}</Badge></span>
                                <span className="min-w-0 text-[13px]"><span className="font-medium text-ink">{c.label}</span><span className="block text-ink-2 [overflow-wrap:anywhere]">{c.detail}</span>{c.fix ? <span className="block text-ink-3">{t('ig.fix', { fix: c.fix })}</span> : null}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </Section>

            <div className="flex flex-col gap-5">
                <Section title={t('ig.options.title')}>
                    <div className="flex flex-col gap-4">
                        <ToggleRow label={t('ig.options.enabled')} hint={t('ig.options.enabledHint')} checked={form.enabled} disabled={!canEdit} onChange={(v) => setForm({ ...form, enabled: v })} />
                        <Select label={t('ig.options.language')} value={form.default_language} disabled={!canEdit} onChange={(e) => setForm({ ...form, default_language: e.target.value as 'en' | 'ur' })} options={[{ value: 'en', label: t('ig.lang.en') }, { value: 'ur', label: t('ig.lang.ur') }]} />
                        <Input label={t('ig.options.cap')} type="number" min={0} inputMode="numeric" value={form.daily_cap} disabled={!canEdit} error={errors.daily_cap} hint={t('ig.options.capHint', { n: status.settings.effective_cap })} onChange={(e) => setForm({ ...form, daily_cap: e.target.value })} />
                        <Input label={t('ig.options.phoneId')} value={form.phone_number_id} disabled={!canEdit} error={errors.phone_number_id} hint={t('ig.options.phoneIdHint')} dir="ltr" onChange={(e) => setForm({ ...form, phone_number_id: e.target.value })} />
                        <p className="text-[13px] text-ink-2" data-testid="ig-usage">{usage}</p>
                        {status.opt_outs > 0 ? <p className="text-[13px] text-ink-3">{t('ig.optOuts', { n: status.opt_outs })}</p> : null}
                    </div>
                </Section>
                {canEdit ? <TestSend status={status} /> : null}
            </div>
        </div>
    );
}

function TestSend({ status }: { status: Status }) {
    const { t } = useI18n();
    const toast = useToast();
    const purposes = status.templates.filter((x) => x.header === null);
    const [to, setTo] = useState('');
    const [purpose, setPurpose] = useState(purposes[0]?.purpose ?? 'report_ready');
    const [locale, setLocale] = useState<'en' | 'ur'>(status.settings.default_language);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | null>(null);
    const [wa, setWa] = useState<string | null>(null);
    const go = async () => {
        setBusy(true);
        setErr(null);
        setWa(null);
        try {
            const r = await api.post<{ message: string; data: { sent: boolean; wa_url?: string } }>(`${W}/test`, { to, purpose, locale });
            if (r.data.wa_url) setWa(r.data.wa_url);
            else toast.success(t('ig.test.queued'));
        } catch (e) {
            setErr(e instanceof HttpError ? (e.firstErrors.to ?? e.message) : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Section title={t('ig.test.title')} hint={t('ig.test.hint')}>
            <div className="flex flex-col gap-4">
                <Input label={t('ig.test.to')} hint={t('ig.test.toHint')} value={to} inputMode="tel" dir="ltr" onChange={(e) => setTo(e.target.value)} error={err ?? undefined} data-testid="ig-test-to" />
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Select label={t('ig.test.message')} value={purpose} onChange={(e) => setPurpose(e.target.value)} options={purposes.map((p) => ({ value: p.purpose, label: t(`ig.purpose.${p.purpose}` as MessageKey) }))} />
                    <Select label={t('ig.test.language')} value={locale} onChange={(e) => setLocale(e.target.value as 'en' | 'ur')} options={[{ value: 'en', label: t('ig.lang.en') }, { value: 'ur', label: t('ig.lang.ur') }]} />
                </div>
                <div><Button variant="primary" icon={<Send className="size-4 rtl:-scale-x-100" aria-hidden />} loading={busy} disabled={to.trim() === ''} onClick={() => void go()} data-testid="ig-test-send">{t('ig.test.send')}</Button></div>
                {wa ? (
                    <div className="rounded-xl bg-active p-3 text-[13px]">
                        <p className="mb-2 text-ink-2">{t('ig.test.fallback')}</p>
                        <a href={wa} target="_blank" rel="noopener noreferrer" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-accent-solid px-4 font-medium text-white"><ExternalLink className="size-4" aria-hidden />{t('ig.test.open')}</a>
                    </div>
                ) : null}
            </div>
        </Section>
    );
}

function RuleEditor({ rule, onChange, allowInherit, disabled, showCopy }: { rule: Rule | null; onChange: (r: Rule | null) => void; allowInherit: boolean; disabled: boolean; showCopy: boolean }) {
    const { t } = useI18n();
    const value = rule ? rule.mode : 'inherit';
    return (
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <Select
                label={t('ig.auto.mode')} value={value} disabled={disabled}
                onChange={(e) => (e.target.value === 'inherit' ? onChange(null) : onChange({ mode: e.target.value as Mode, content: rule?.content ?? 'pdf', copy_referrer: rule?.copy_referrer ?? false }))}
                options={[...(allowInherit ? [{ value: 'inherit', label: t('ig.auto.mode.inherit') }] : []), ...MODES.map((m) => ({ value: m, label: t(`ig.auto.mode.${m}` as MessageKey) }))]}
            />
            {rule && rule.mode !== 'off' ? (
                <Select label={t('ig.auto.content')} value={rule.content} disabled={disabled} onChange={(e) => onChange({ ...rule, content: e.target.value as Content })} options={[{ value: 'pdf', label: t('ig.auto.content.pdf') }, { value: 'link', label: t('ig.auto.content.link') }]} />
            ) : null}
            {showCopy && rule && rule.mode !== 'off' ? <div className="sm:col-span-2"><ToggleRow label={t('ig.auto.copy')} hint={t('ig.auto.copyHint')} checked={rule.copy_referrer} disabled={disabled} onChange={(v) => onChange({ ...rule, copy_referrer: v })} /></div> : null}
        </div>
    );
}

function AutoTab({ status, auto, setAuto, canEdit }: { status: Status; auto: Status['auto_send']; setAuto: (a: Status['auto_send']) => void; canEdit: boolean }) {
    const { t } = useI18n();
    const setList = (key: 'branches' | 'departments', id: string, rule: Rule | null) => setAuto({ ...auto, [key]: auto[key].map((x) => (x.id === id ? { ...x, rule } : x)) });
    const list = (key: 'branches' | 'departments', title: string) => auto[key].length === 0 ? null : (
        <Section title={title} hint={t('ig.auto.overrideHint')}>
            <ul className="flex flex-col divide-y divide-[var(--border)]">
                {auto[key].map((x) => (
                    <li key={x.id} className="grid grid-cols-1 gap-3 py-3 lg:grid-cols-[minmax(10rem,14rem)_1fr]">
                        <p className="pt-2 text-sm font-medium text-ink">{x.name}</p>
                        <RuleEditor rule={x.rule} onChange={(r) => setList(key, x.id, r)} allowInherit disabled={!canEdit} showCopy={false} />
                    </li>
                ))}
            </ul>
        </Section>
    );
    return (
        <div className="flex flex-col gap-5" data-testid="ig-auto">
            <Section title={t('ig.auto.title')} hint={t('ig.auto.intro')}>
                {!status.cloud_active ? <p role="status" className="mb-4 rounded-xl bg-warning-soft px-4 py-3 text-[13px] text-ink">{t('ig.auto.notConnected')}</p> : null}
                <h3 className="mb-2 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{t('ig.auto.company')}</h3>
                <RuleEditor rule={auto.company} onChange={(r) => r && setAuto({ ...auto, company: r })} allowInherit={false} disabled={!canEdit} showCopy />
                <p className="mt-4 max-w-3xl text-[13px] text-ink-3">{t('ig.auto.rules')}</p>
            </Section>
            {list('branches', t('ig.auto.branches'))}
            {list('departments', t('ig.auto.departments'))}
        </div>
    );
}

function TemplatesTab({ status, form, setForm, canEdit, errors }: { status: Status; form: Form; setForm: (f: Form) => void; canEdit: boolean; errors: Record<string, string> }) {
    const { t } = useI18n();
    const [open, setOpen] = useState<string | null>(null);
    const set = (p: string, k: 'name' | 'en' | 'ur', v: string) => setForm({ ...form, templates: { ...form.templates, [p]: { ...form.templates[p]!, [k]: v } } });
    const badge = (s: string | null) => (s === null ? <span className="text-[13px] text-ink-3">{t('ig.tpl.notChecked')}</span> : <Badge tone={TPL_TONE[s] ?? 'neutral'}>{t(`ig.status.${s}` as MessageKey)}</Badge>);
    return (
        <Section title={t('ig.tpl.title')} hint={t('ig.tpl.hint')}>
            <ul className="flex flex-col divide-y divide-[var(--border)]" data-testid="ig-templates">
                {status.templates.map((x) => {
                    const f = form.templates[x.purpose]!;
                    return (
                        <li key={x.purpose} className="py-4">
                            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                                <h3 className="text-[15px] font-semibold text-ink">{t(`ig.purpose.${x.purpose}` as MessageKey)}</h3>
                                <div className="flex flex-wrap items-center gap-2 text-[13px] text-ink-3">{t('ig.tpl.status')}: <span className="inline-flex items-center gap-1">EN {badge(x.status_en)}</span><span className="inline-flex items-center gap-1">UR {badge(x.status_ur)}</span></div>
                            </div>
                            <div className="grid grid-cols-1 gap-3 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]">
                                <Input label={t('ig.tpl.name')} value={f.name} disabled={!canEdit} dir="ltr" error={errors[`templates.${x.purpose}.name`]} onChange={(e) => set(x.purpose, 'name', e.target.value)} />
                                <Input label={t('ig.tpl.codeEn')} value={f.en} disabled={!canEdit} dir="ltr" error={errors[`templates.${x.purpose}.en`]} onChange={(e) => set(x.purpose, 'en', e.target.value)} />
                                <Input label={t('ig.tpl.codeUr')} value={f.ur} disabled={!canEdit} dir="ltr" error={errors[`templates.${x.purpose}.ur`]} onChange={(e) => set(x.purpose, 'ur', e.target.value)} />
                            </div>
                            {x.reason_en && x.reason_en !== 'NONE' ? <p className="mt-2 text-[13px] text-danger"><bdi>{x.reason_en}</bdi></p> : null}
                            <button type="button" className="mt-2 text-[13px] font-medium text-accent hover:underline" aria-expanded={open === x.purpose} onClick={() => setOpen(open === x.purpose ? null : x.purpose)}>{open === x.purpose ? t('ig.tpl.hideText') : t('ig.tpl.showText')}</button>
                            {open === x.purpose ? (
                                <div className="mt-2 grid grid-cols-1 gap-3 rounded-xl bg-active p-3 text-[13px] lg:grid-cols-2">
                                    <div><p className="mb-1 font-medium text-ink-2">{t('ig.lang.en')}</p><p className="whitespace-pre-wrap text-ink [overflow-wrap:anywhere]" dir="ltr">{x.text_en}</p></div>
                                    <div><p className="mb-1 font-medium text-ink-2">{t('ig.lang.ur')}</p><p className="whitespace-pre-wrap text-ink [overflow-wrap:anywhere]" dir="rtl">{x.text_ur}</p></div>
                                    <p className="text-ink-3 lg:col-span-2"><bdi>{t('ig.tpl.vars', { vars: x.vars.map((v, i) => `{{${i + 1}}}=${v}`).join('  ') })}</bdi> · {t('ig.tpl.category')}{x.header ? ` · ${t('ig.tpl.docHeader')}` : ''}</p>
                                </div>
                            ) : null}
                        </li>
                    );
                })}
            </ul>
        </Section>
    );
}

function MessagesTab({ canRetry }: { canRetry: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const [rows, setRows] = useState<Msg[] | null>(null);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1 });
    const [page, setPage] = useState(1);
    const [st, setSt] = useState('');
    const [tick, setTick] = useState(0);
    const [err, setErr] = useState<string | null>(null);
    useEffect(() => {
        api.get<{ data: Msg[]; meta: { current_page: number; last_page: number } }>(`${W}/messages`, { page, per_page: 15, 'filter[status]': st }).then((r) => { setRows(r.data); setMeta(r.meta); }).catch(() => setErr(t('common.error')));
    }, [page, st, tick, t]);
    const retry = async (id: string) => {
        try {
            await api.post(`${W}/messages/${id}/retry`);
            toast.success(t('ig.log.retried'));
            setTick((n) => n + 1);
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        }
    };
    const statuses = ['queued', 'sent', 'delivered', 'read', 'failed', 'blocked', 'received'];
    return (
        <Section title={t('ig.log.title')} action={<div className="w-48"><Select label={t('ig.log.status')} value={st} onChange={(e) => { setSt(e.target.value); setPage(1); }} options={[{ value: '', label: t('ig.log.all') }, ...statuses.map((s) => ({ value: s, label: t(`ig.msg.${s}` as MessageKey) }))]} /></div>}>
            <FormAlert message={err} />
            {!rows ? <Skeleton className="h-40 w-full" /> : rows.length === 0 ? (
                <EmptyState icon={MessageCircle} title={t('ig.log.empty')} description={t('ig.log.emptyHint')} />
            ) : (
                <>
                    <div className="overflow-x-auto" role="region" aria-label={t('ig.log.title')} tabIndex={0}>
                        <table className="w-full min-w-[40rem] text-[13px]">
                            <thead><tr className="text-start text-xs text-ink-3">{['when', 'to', 'what', 'status', 'detail'].map((c) => <th key={c} scope="col" className="px-3 py-2 text-start font-medium">{t(`ig.log.${c}` as MessageKey)}</th>)}</tr></thead>
                            <tbody>
                                {rows.map((m) => (
                                    <tr key={m.id} className="border-t border-[var(--border)]">
                                        <td className="px-3 py-2.5 whitespace-nowrap text-ink-2">{formatDate(m.created_at, true)}</td>
                                        <td className="px-3 py-2.5 whitespace-nowrap" dir="ltr"><bdi>{m.recipient}</bdi></td>
                                        <td className="px-3 py-2.5 text-ink">{t(`ig.purpose.${m.purpose}` as MessageKey)}<span className="ms-2 text-ink-3">{m.direction === 'in' ? t('ig.log.in') : ''}</span></td>
                                        <td className="px-3 py-2.5"><Badge tone={MSG_TONE[m.status] ?? 'neutral'}>{t(`ig.msg.${m.status}` as MessageKey)}</Badge></td>
                                        <td className="px-3 py-2.5 text-ink-2 [overflow-wrap:anywhere]">
                                            {m.error ?? (m.attempts > 1 ? t('ig.log.attempts', { n: m.attempts }) : '')}
                                            {canRetry && m.status === 'failed' && m.direction === 'out' ? <Button size="sm" className="ms-2" onClick={() => void retry(m.id)}>{t('ig.log.retry')}</Button> : null}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="mt-3 flex items-center justify-between gap-2 text-[13px] text-ink-3">
                        <span>{t('ig.log.page', { p: meta.current_page, n: meta.last_page })}</span>
                        <span className="flex gap-2"><Button size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>{t('ig.log.prev')}</Button><Button size="sm" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>{t('ig.log.next')}</Button></span>
                    </div>
                </>
            )}
        </Section>
    );
}
