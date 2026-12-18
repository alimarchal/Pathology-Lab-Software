import { useCallback, useEffect, useMemo, useState } from 'react';
import { CheckCircle2, MessageSquareText, Send, Trash2, XCircle } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Input, Select, Skeleton, Switch, Textarea, useToast, type Tone } from '@/components/ui';
import { Section } from '@/components/admin/kit';
import { ErrorBox } from '@/components/books/kit';
import { api, firstErrors, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

const S = '/settings/integrations/sms';
const KEYS = ['report_ready', 'report_bundle', 'test'] as const;
const LOCALES = ['en', 'ur'] as const;

interface Status {
    mode: 'http' | 'log';
    gateway: { host: string | null; method: string; body_format: string; number_format: string; success_status: string; private_hosts_allowed: boolean; timeout: number; tries: number };
    env: Array<{ name: string; set: boolean }>;
    settings: { enabled: boolean; sender_id: string | null; env_sender: string | null; effective_sender: string | null };
    templates: { defaults: Record<string, Record<string, string>>; effective: Record<string, Record<string, string>>; overrides: Record<string, Record<string, string>>; allowed: Record<string, string[]>; max: number };
    opt_outs: Array<{ id: string; phone: string; source: string; at: string }>;
    recent: Array<{ id: string; to: string; template: string; status: string; error: string | null; provider_status: string | null; attempts: number; at: string | null }>;
}

interface TestResult { ok: boolean; error: string | null; to: string; mode: string; text: string; encoding: string; segments: number; units: number; provider_ref: string | null }

const GSM = /^[\x20-\x7E\n\r£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà]*$/;

/** Rough SMS size while typing: GSM-7 160/153, anything else (Urdu, curly quotes) UCS-2 70/67. The test send shows the exact figure. */
function estimate(text: string): { unicode: boolean; units: number; segments: number } {
    const unicode = !GSM.test(text);
    const units = Array.from(text).reduce((n, ch) => n + ((ch.codePointAt(0) ?? 0) > 0xffff ? 2 : 1), 0);
    const [single, multi] = unicode ? [70, 67] : [160, 153];
    return { unicode, units, segments: units === 0 ? 0 : units <= single ? 1 : Math.ceil(units / multi) };
}

const STATUS_TONE: Record<string, Tone> = { sent: 'success', queued: 'warning', failed: 'danger' };

export default function IntegrationsSms() {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const canEdit = can('settings.update');
    const [st, setSt] = useState<Status | null>(null);
    const [error, setError] = useState<HttpError | null>(null);
    const [enabled, setEnabled] = useState(true);
    const [sender, setSender] = useState('');
    const [texts, setTexts] = useState<Record<string, Record<string, string>>>({});
    const [errs, setErrs] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [phone, setPhone] = useState('');
    const [locale, setLocale] = useState<'en' | 'ur'>('en');
    const [testing, setTesting] = useState(false);
    const [result, setResult] = useState<TestResult | null>(null);
    const [optPhone, setOptPhone] = useState('');
    const [optErr, setOptErr] = useState('');

    const apply = useCallback((s: Status): void => {
        setSt(s);
        setEnabled(s.settings.enabled);
        setSender(s.settings.sender_id ?? '');
        setTexts(Object.fromEntries(LOCALES.map((l) => [l, Object.fromEntries(KEYS.map((k) => [k, s.templates.overrides[l]?.[k] ?? '']))])));
    }, []);

    const load = useCallback((): void => {
        setError(null);
        api.get<{ data: Status }>(`${S}/status`).then((r) => apply(r.data)).catch((e: unknown) => setError(e instanceof HttpError ? e : new HttpError(0, t('common.loadError'))));
    }, [apply, t]);

    useEffect(load, [load]);

    const dirty = useMemo(() => {
        if (!st) return false;
        const base = st.templates.overrides;
        return enabled !== st.settings.enabled || sender !== (st.settings.sender_id ?? '') || LOCALES.some((l) => KEYS.some((k) => (texts[l]?.[k] ?? '') !== (base[l]?.[k] ?? '')));
    }, [st, enabled, sender, texts]);

    const save = async (): Promise<void> => {
        setSaving(true);
        setErrs({});
        try {
            const r = await api.put<{ data: Status }>(S, { enabled, sender_id: sender.trim() || null, templates: texts });
            apply(r.data);
            toast.success(t('pt.sms.saved'));
        } catch (e) {
            if (e instanceof HttpError) setErrs(firstErrors(e.errors));
            else toast.error(t('common.loadError'));
        } finally {
            setSaving(false);
        }
    };

    const sendTest = async (): Promise<void> => {
        setTesting(true);
        setResult(null);
        setErrs((e) => ({ ...e, phone: '' }));
        try {
            const r = await api.post<{ data: TestResult }>(`${S}/test`, { phone, locale });
            setResult(r.data);
            load();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) {
                const detail = e.context as unknown as TestResult | null;
                if (detail && 'ok' in detail) {
                    setResult(detail);
                    load();
                } else setErrs((x) => ({ ...x, phone: firstErrors(e.errors).phone ?? e.message }));
            } else toast.error(t('common.loadError'));
        } finally {
            setTesting(false);
        }
    };

    const addOptOut = async (): Promise<void> => {
        setOptErr('');
        try {
            const r = await api.post<{ data: Status }>(`${S}/opt-outs`, { phone: optPhone });
            setSt(r.data);
            setOptPhone('');
        } catch (e) {
            setOptErr(e instanceof HttpError ? (firstErrors(e.errors).phone ?? e.message) : t('common.loadError'));
        }
    };

    const resume = async (id: string): Promise<void> => {
        try {
            const r = await api.delete<{ data: Status }>(`${S}/opt-outs/${id}`);
            setSt(r.data);
        } catch {
            toast.error(t('common.loadError'));
        }
    };

    const title = t('pt.sms.title');

    return (
        <AppLayout title={title} wide>
            <div className="mb-5">
                <h1 className="text-xl font-semibold text-ink">{title}</h1>
                <p className="max-w-3xl text-[14px] text-ink-2">{t('pt.sms.intro')}</p>
            </div>
            {error ? <ErrorBox error={error} onRetry={load} /> : !st ? (
                <div className="flex flex-col gap-4"><Skeleton className="h-40 w-full rounded-2xl" /><Skeleton className="h-64 w-full rounded-2xl" /></div>
            ) : (
                <div className="flex flex-col gap-5">
                    <Section title={t('pt.sms.status')} action={<Badge tone={st.mode === 'http' ? 'success' : 'warning'} dot data-testid="sms-mode">{st.mode === 'http' ? t('pt.sms.mode.http') : t('pt.sms.mode.log')}</Badge>}>
                        {st.mode === 'log' ? <p className="rounded-xl bg-warning/10 px-4 py-3 text-[13px] text-ink" role="note">{t('pt.sms.logNote')}</p> : null}
                        <dl className="mt-3 grid grid-cols-1 gap-x-8 gap-y-2 text-[14px] sm:grid-cols-2 xl:grid-cols-3">
                            <div><dt className="text-ink-3">{t('pt.sms.gateway')}</dt><dd className="text-ink"><bdi dir="ltr">{st.gateway.host ?? '—'}</bdi></dd></div>
                            <div><dt className="text-ink-3">{t('pt.sms.request')}</dt><dd className="text-ink"><bdi dir="ltr">{st.gateway.method} · {st.gateway.body_format} · {st.gateway.number_format}</bdi></dd></div>
                            <div><dt className="text-ink-3">{t('pt.sms.success')}</dt><dd className="text-ink"><bdi dir="ltr">HTTP {st.gateway.success_status}</bdi></dd></div>
                            <div><dt className="text-ink-3">{t('pt.sms.timeouts')}</dt><dd className="text-ink">{t('pt.sms.timeoutsValue', { s: st.gateway.timeout, n: st.gateway.tries })}</dd></div>
                            <div><dt className="text-ink-3">{t('pt.sms.effectiveSender')}</dt><dd className="text-ink"><bdi dir="ltr">{st.settings.effective_sender ?? t('pt.sms.gatewayDefault')}</bdi></dd></div>
                        </dl>
                        <ul className="mt-4 flex flex-wrap gap-2" aria-label={t('pt.sms.envTitle')}>
                            {st.env.map((e) => (
                                <li key={e.name}><Badge tone={e.set ? 'success' : 'neutral'}><bdi dir="ltr">{e.name}</bdi> · {e.set ? t('pt.sms.envSet') : t('pt.sms.envUnset')}</Badge></li>
                            ))}
                        </ul>
                        <p className="mt-3 text-[13px] text-ink-3">{t('pt.sms.envNote')}</p>
                    </Section>

                    <Section title={t('pt.sms.settings')} hint={t('pt.sms.settingsHint')}>
                        <div className="grid max-w-3xl grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="flex items-center justify-between gap-4 rounded-xl bg-hover/60 px-4 py-3 sm:col-span-2">
                                <div><p className="text-sm font-medium text-ink">{t('pt.sms.enabled')}</p><p className="text-[13px] text-ink-3">{t('pt.sms.enabledHint')}</p></div>
                                <Switch checked={enabled} onChange={setEnabled} label={t('pt.sms.enabled')} disabled={!canEdit} data-testid="sms-enabled" />
                            </div>
                            <Input label={t('pt.sms.senderId')} hint={t('pt.sms.senderHint')} value={sender} onChange={(e) => setSender(e.target.value)} error={errs.sender_id} maxLength={15} disabled={!canEdit} data-testid="sms-sender" autoComplete="off" />
                        </div>
                    </Section>

                    <Section title={t('pt.sms.templates')} hint={t('pt.sms.templatesHint', { n: st.templates.max })}>
                        <div className="grid grid-cols-1 gap-5 xl:grid-cols-2">
                            {LOCALES.map((l) => (
                                <div key={l} className="flex flex-col gap-4" data-testid={`sms-tpl-${l}`}>
                                    <h3 className="text-[14px] font-semibold text-ink">{l === 'en' ? t('pt.sms.english') : t('pt.sms.urdu')}</h3>
                                    {KEYS.map((k) => {
                                        const value = texts[l]?.[k] ?? '';
                                        const effective = value.trim() !== '' ? value : (st.templates.effective[l]?.[k] ?? '');
                                        const e = estimate(effective);
                                        const vars = st.templates.allowed[k]?.map((x) => `{${x}}`).join(' ') ?? '';
                                        return (
                                            <div key={k}>
                                                <Textarea
                                                    label={t(`pt.sms.tpl.${k}` as MessageKey)}
                                                    value={value}
                                                    onChange={(ev) => setTexts((cur) => ({ ...cur, [l]: { ...cur[l], [k]: ev.target.value } }))}
                                                    placeholder={st.templates.defaults[l]?.[k]}
                                                    dir={l === 'ur' ? 'rtl' : 'ltr'}
                                                    lang={l}
                                                    rows={3}
                                                    error={errs[`templates.${l}.${k}`]}
                                                    hint={t('pt.sms.vars', { vars })}
                                                    disabled={!canEdit}
                                                    maxLength={2000}
                                                />
                                                <p className="mt-1 text-[12px] text-ink-3" data-testid={`sms-count-${l}-${k}`}>
                                                    {t('pt.sms.count', { units: e.units, segments: e.segments, enc: e.unicode ? t('pt.sms.unicode') : t('pt.sms.plain') })}
                                                </p>
                                            </div>
                                        );
                                    })}
                                </div>
                            ))}
                        </div>
                        {canEdit ? (
                            <div className="mt-5 flex justify-end">
                                <Button variant="primary" onClick={() => void save()} loading={saving} disabled={!dirty} data-testid="sms-save">{t('pt.sms.save')}</Button>
                            </div>
                        ) : null}
                    </Section>

                    <Section title={t('pt.sms.test')} hint={t('pt.sms.testHint')}>
                        <div className="grid max-w-3xl grid-cols-1 gap-4 sm:grid-cols-[1fr_180px_auto] sm:items-end">
                            <Input label={t('pt.sms.testPhone')} value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="0300 1234567" inputMode="tel" error={errs.phone} data-testid="sms-test-phone" autoComplete="off" dir="ltr" />
                            <Select label={t('pt.sms.testLang')} value={locale} onChange={(e) => setLocale(e.target.value as 'en' | 'ur')} options={[{ value: 'en', label: t('pt.sms.english') }, { value: 'ur', label: t('pt.sms.urdu') }]} />
                            <Button variant="primary" icon={<Send className="size-4 rtl:-scale-x-100" aria-hidden />} onClick={() => void sendTest()} loading={testing} disabled={!canEdit || phone.trim() === ''} data-testid="sms-test-send">{t('pt.sms.testSend')}</Button>
                        </div>
                        {result ? (
                            <div className={`mt-4 flex max-w-3xl items-start gap-3 rounded-xl px-4 py-3 text-[14px] ${result.ok ? 'bg-success/10' : 'bg-danger/10'}`} role="status" data-testid="sms-test-result">
                                {result.ok ? <CheckCircle2 className="mt-0.5 size-5 shrink-0 text-success" aria-hidden /> : <XCircle className="mt-0.5 size-5 shrink-0 text-danger" aria-hidden />}
                                <div className="min-w-0">
                                    <p className="font-medium text-ink">{result.ok ? (result.mode === 'log' ? t('pt.sms.testLogged', { to: result.to }) : t('pt.sms.testSent', { to: result.to })) : t('pt.sms.testFailed', { to: result.to })}</p>
                                    {result.error ? <p className="text-danger">{result.error}</p> : null}
                                    <p className="mt-1 text-[13px] text-ink-2" dir="auto">{result.text}</p>
                                    <p className="mt-1 text-[12px] text-ink-3">{t('pt.sms.count', { units: result.units, segments: result.segments, enc: result.encoding })}</p>
                                </div>
                            </div>
                        ) : null}
                    </Section>

                    <Section title={t('pt.sms.optOuts')} hint={t('pt.sms.optOutsHint')}>
                        {canEdit ? (
                            <div className="mb-4 flex max-w-xl flex-wrap items-start gap-3">
                                <div className="min-w-48 flex-1"><Input label={t('pt.sms.optPhone')} value={optPhone} onChange={(e) => setOptPhone(e.target.value)} error={optErr} inputMode="tel" dir="ltr" data-testid="sms-opt-phone" autoComplete="off" /></div>
                                <Button className="mt-[26px]" onClick={() => void addOptOut()} disabled={optPhone.trim() === ''} data-testid="sms-opt-add">{t('pt.sms.optAdd')}</Button>
                            </div>
                        ) : null}
                        {st.opt_outs.length === 0 ? <p className="text-[14px] text-ink-3">{t('pt.sms.optNone')}</p> : (
                            <ul className="divide-y divide-line rounded-xl bg-hover/40" data-testid="sms-opt-list">
                                {st.opt_outs.map((o) => (
                                    <li key={o.id} className="flex items-center justify-between gap-3 px-4 py-2.5 text-[14px]">
                                        <span><bdi dir="ltr" className="font-medium text-ink">{o.phone}</bdi> <span className="text-ink-3">· {formatDate(o.at)} · {t(`pt.sms.src.${o.source}` as MessageKey)}</span></span>
                                        {canEdit ? <Button size="sm" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void resume(o.id)} aria-label={t('pt.sms.optResume', { n: o.phone })}>{t('pt.sms.optResumeShort')}</Button> : null}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>

                    <Section title={t('pt.sms.recent')} hint={t('pt.sms.recentHint')}>
                        {st.recent.length === 0 ? (
                            <p className="flex items-center gap-2 text-[14px] text-ink-3"><MessageSquareText className="size-4" aria-hidden />{t('pt.sms.recentNone')}</p>
                        ) : (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[560px] border-collapse text-[14px]">
                                    <thead><tr className="border-b border-line text-[12px] tracking-wide text-ink-3 uppercase"><th className="px-3 py-2 text-start font-semibold">{t('pt.audit.when')}</th><th className="px-3 py-2 text-start font-semibold">{t('pt.sms.to')}</th><th className="px-3 py-2 text-start font-semibold">{t('pt.sms.kind')}</th><th className="px-3 py-2 text-start font-semibold">{t('mis.status')}</th></tr></thead>
                                    <tbody>
                                        {st.recent.map((m) => (
                                            <tr key={m.id} className="border-b border-line last:border-0">
                                                <td className="px-3 py-2 whitespace-nowrap text-ink-2">{m.at ? formatDate(m.at, true) : '—'}</td>
                                                <td className="px-3 py-2"><bdi dir="ltr">{m.to}</bdi></td>
                                                <td className="px-3 py-2 text-ink-2">{m.template}</td>
                                                <td className="px-3 py-2"><Badge tone={STATUS_TONE[m.status] ?? 'neutral'}>{m.status}</Badge>{m.error ? <span className="ms-2 text-[12px] text-danger">{m.error}</span> : null}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Section>
                </div>
            )}
        </AppLayout>
    );
}
