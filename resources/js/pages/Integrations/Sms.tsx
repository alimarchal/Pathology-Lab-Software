import { useCallback, useEffect, useMemo, useState } from 'react';
import { AlertCircle, CheckCircle2, MessageSquareText, Send, Trash2, XCircle } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, EmptyState, Input, Select, SettingRow, SettingsGroup, Skeleton, Switch, Table, Tabs, Textarea, controlClass, useToast, type Column, type Tone } from '@/components/ui';
import { StickyBar } from '@/components/admin/kit';
import { api, firstErrors, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

const S = '/settings/integrations/sms';
type TabKey = 'settings' | 'texts' | 'optouts' | 'log';
type Sent = Status['recent'][number];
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
    const [tab, setTab] = useState<TabKey>('settings');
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

    const columns: Column<Sent>[] = [
        { key: 'when', header: t('pt.audit.when'), cell: (m) => <span className="whitespace-nowrap text-ink-2">{m.at ? formatDate(m.at, true) : ''}</span> },
        { key: 'to', header: t('pt.sms.to'), cell: (m) => <bdi dir="ltr">{m.to}</bdi> },
        { key: 'kind', header: t('pt.sms.kind'), cell: (m) => ((KEYS as ReadonlyArray<string>).includes(m.template) ? t(`pt.sms.tpl.${m.template}` as MessageKey) : m.template) },
        { key: 'st', header: t('mis.status'), cell: (m) => <span className="flex flex-col items-start gap-1"><Badge tone={STATUS_TONE[m.status] ?? 'neutral'}>{m.status in STATUS_TONE ? t(`ig.msg.${m.status}` as MessageKey) : m.status}</Badge>{m.error ? <span className="max-w-xs text-[12px] whitespace-normal text-danger">{m.error}</span> : null}</span> },
    ];
    const fact = 'text-[14px] text-ink-2 sm:text-end';

    return (
        <AppLayout title={t('pt.sms.title')} subtitle={st ? <span data-testid="sms-mode"><Badge tone={st.mode === 'http' ? 'success' : 'warning'} dot>{st.mode === 'http' ? t('pt.sms.mode.http') : t('pt.sms.mode.log')}</Badge></span> : undefined}>
            {error ? (
                <Card><EmptyState icon={AlertCircle} title={t('list.errorTitle')} description={error.message} action={<Button onClick={load}>{t('common.retry')}</Button>} /></Card>
            ) : !st ? <Skeleton className="h-64 w-full rounded-2xl" /> : (
                <div className="flex flex-col gap-5">
                    <div className="min-w-0 max-w-full [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs<TabKey> value={tab} onChange={setTab} items={[{ key: 'settings', label: t('sm.tab.settings') }, { key: 'texts', label: t('sm.tab.texts') }, { key: 'optouts', label: t('sm.tab.optouts'), count: st.opt_outs.length || undefined }, { key: 'log', label: t('sm.tab.log') }]} /></div>

                    {tab === 'settings' ? (
                        <div className="flex max-w-3xl flex-col gap-6">
                            <SettingsGroup footer={st.mode === 'log' ? <span role="note">{t('pt.sms.logNote')}</span> : undefined}>
                                <SettingRow inline label={t('pt.sms.enabled')} help={t('pt.sms.enabledHint')}><Switch checked={enabled} onChange={setEnabled} label={t('pt.sms.enabled')} disabled={!canEdit} data-testid="sms-enabled" /></SettingRow>
                                <SettingRow label={t('pt.sms.senderId')} help={t('pt.sms.senderHint')} error={errs.sender_id}>
                                    <input aria-label={t('pt.sms.senderId')} dir="ltr" className={controlClass} value={sender} placeholder={st.settings.effective_sender ?? t('pt.sms.gatewayDefault')} onChange={(e) => setSender(e.target.value)} maxLength={15} disabled={!canEdit} data-testid="sms-sender" autoComplete="off" />
                                </SettingRow>
                            </SettingsGroup>

                            {canEdit ? (
                                <SettingsGroup title={t('pt.sms.test')} description={t('pt.sms.testHint')}>
                                    <div className="px-4 py-4 sm:px-5">
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-[1fr_150px_auto] sm:items-end">
                                            <Input label={t('pt.sms.testPhone')} value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="0300 1234567" inputMode="tel" error={errs.phone} data-testid="sms-test-phone" autoComplete="off" dir="ltr" />
                                            <Select label={t('pt.sms.testLang')} value={locale} onChange={(e) => setLocale(e.target.value as 'en' | 'ur')} options={[{ value: 'en', label: t('pt.sms.english') }, { value: 'ur', label: t('pt.sms.urdu') }]} />
                                            <Button className="h-10" icon={<Send className="size-4 rtl:-scale-x-100" aria-hidden />} onClick={() => void sendTest()} loading={testing} disabled={phone.trim() === ''} data-testid="sms-test-send">{t('pt.sms.testSend')}</Button>
                                        </div>
                                        {result ? (
                                            <div className={`mt-4 flex items-start gap-3 rounded-xl px-4 py-3 text-[14px] ${result.ok ? 'bg-success-soft' : 'bg-danger-soft'}`} role="status" data-testid="sms-test-result">
                                                {result.ok ? <CheckCircle2 className="mt-0.5 size-5 shrink-0 text-success" aria-hidden /> : <XCircle className="mt-0.5 size-5 shrink-0 text-danger" aria-hidden />}
                                                <div className="min-w-0">
                                                    <p className="font-medium text-ink">{result.ok ? (result.mode === 'log' ? t('pt.sms.testLogged', { to: result.to }) : t('pt.sms.testSent', { to: result.to })) : t('pt.sms.testFailed', { to: result.to })}</p>
                                                    {result.error ? <p className="text-danger">{result.error}</p> : null}
                                                    <p className="mt-1 text-[13px] break-words text-ink-2" dir="auto">{result.text}</p>
                                                    <p className="mt-1 text-[12px] text-ink-3">{t('pt.sms.count', { units: result.units, segments: result.segments, enc: result.encoding })}</p>
                                                </div>
                                            </div>
                                        ) : null}
                                    </div>
                                </SettingsGroup>
                            ) : null}

                            <details>
                                <summary className="cursor-pointer px-1 text-[14px] font-medium text-accent">{t('sm.gatewayDetails')}</summary>
                                <div className="mt-3">
                                    <SettingsGroup footer={t('pt.sms.envNote')}>
                                        <SettingRow label={t('pt.sms.gateway')}><p className={fact}><bdi dir="ltr">{st.gateway.host ?? '-'}</bdi></p></SettingRow>
                                        <SettingRow label={t('pt.sms.request')}><p className={fact}><bdi dir="ltr">{st.gateway.method} · {st.gateway.body_format} · {st.gateway.number_format}</bdi></p></SettingRow>
                                        <SettingRow label={t('pt.sms.success')}><p className={fact}><bdi dir="ltr">HTTP {st.gateway.success_status}</bdi></p></SettingRow>
                                        <SettingRow label={t('pt.sms.timeouts')}><p className={fact}>{t('pt.sms.timeoutsValue', { s: st.gateway.timeout, n: st.gateway.tries })}</p></SettingRow>
                                        <SettingRow label={t('pt.sms.effectiveSender')}><p className={fact}><bdi dir="ltr">{st.settings.effective_sender ?? t('pt.sms.gatewayDefault')}</bdi></p></SettingRow>
                                        <SettingRow label={t('pt.sms.envTitle')} stacked>
                                            <ul className="flex flex-wrap gap-2" aria-label={t('pt.sms.envTitle')}>
                                                {st.env.map((e) => <li key={e.name}><Badge tone={e.set ? 'success' : 'neutral'}><bdi dir="ltr">{e.name}</bdi> · {e.set ? t('pt.sms.envSet') : t('pt.sms.envUnset')}</Badge></li>)}
                                            </ul>
                                        </SettingRow>
                                    </SettingsGroup>
                                </div>
                            </details>
                        </div>
                    ) : null}

                    {tab === 'texts' ? (
                        <div className="grid grid-cols-1 gap-6 xl:grid-cols-2">
                            {LOCALES.map((l) => (
                                <div key={l} data-testid={`sms-tpl-${l}`}>
                                    <SettingsGroup title={l === 'en' ? t('pt.sms.english') : t('pt.sms.urdu')} description={t('pt.sms.templatesHint', { n: st.templates.max })}>
                                        {KEYS.map((k) => {
                                            const value = texts[l]?.[k] ?? '';
                                            const e = estimate(value.trim() !== '' ? value : (st.templates.effective[l]?.[k] ?? ''));
                                            const vars = st.templates.allowed[k]?.map((x) => `{${x}}`).join(' ') ?? '';
                                            return (
                                                <div key={k} className="px-4 py-4 sm:px-5">
                                                    <Textarea
                                                        label={t(`pt.sms.tpl.${k}` as MessageKey)} value={value} placeholder={st.templates.defaults[l]?.[k]} dir={l === 'ur' ? 'rtl' : 'ltr'} lang={l} rows={3}
                                                        onChange={(ev) => setTexts((cur) => ({ ...cur, [l]: { ...cur[l], [k]: ev.target.value } }))}
                                                        error={errs[`templates.${l}.${k}`]} hint={t('pt.sms.vars', { vars })} disabled={!canEdit} maxLength={2000}
                                                    />
                                                    <p className="mt-1 text-[12px] text-ink-3" data-testid={`sms-count-${l}-${k}`}>{t('pt.sms.count', { units: e.units, segments: e.segments, enc: e.unicode ? t('pt.sms.unicode') : t('pt.sms.plain') })}</p>
                                                </div>
                                            );
                                        })}
                                    </SettingsGroup>
                                </div>
                            ))}
                        </div>
                    ) : null}

                    {tab === 'optouts' ? (
                        <div className="max-w-3xl">
                            <SettingsGroup description={t('pt.sms.optOutsHint')}>
                                {canEdit ? (
                                    <div className="flex flex-wrap items-start gap-3 px-4 py-4 sm:px-5">
                                        <div className="min-w-48 flex-1"><Input label={t('pt.sms.optPhone')} value={optPhone} onChange={(e) => setOptPhone(e.target.value)} error={optErr} inputMode="tel" dir="ltr" data-testid="sms-opt-phone" autoComplete="off" /></div>
                                        <Button className="mt-[26px] h-10" onClick={() => void addOptOut()} disabled={optPhone.trim() === ''} data-testid="sms-opt-add">{t('pt.sms.optAdd')}</Button>
                                    </div>
                                ) : null}
                                {st.opt_outs.length === 0 ? <p className="px-4 py-3 text-[14px] text-ink-3 sm:px-5">{t('pt.sms.optNone')}</p> : (
                                    <ul className="divide-y divide-line" data-testid="sms-opt-list">
                                        {st.opt_outs.map((o) => (
                                            <li key={o.id} className="flex items-center justify-between gap-3 px-4 py-2.5 text-[14px] sm:px-5">
                                                <span><bdi dir="ltr" className="font-medium text-ink">{o.phone}</bdi> <span className="text-ink-3">· {formatDate(o.at)} · {t(`pt.sms.src.${o.source}` as MessageKey)}</span></span>
                                                {canEdit ? <Button size="sm" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void resume(o.id)} aria-label={t('pt.sms.optResume', { n: o.phone })}>{t('pt.sms.optResumeShort')}</Button> : null}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </SettingsGroup>
                        </div>
                    ) : null}

                    {tab === 'log' ? (
                        <Card className="overflow-hidden">
                            {st.recent.length === 0 ? <EmptyState icon={MessageSquareText} title={t('pt.sms.recentNone')} /> : <Table columns={columns} rows={st.recent} rowKey={(m) => m.id} caption={t('pt.sms.recent')} />}
                        </Card>
                    ) : null}

                    {canEdit && dirty ? (
                        <StickyBar note={Object.values(errs).some(Boolean) ? <span className="text-danger">{Object.values(errs).find(Boolean)}</span> : t('ig.unsaved')}>
                            <Button onClick={() => apply(st)}>{t('ro.discard')}</Button>
                            <Button variant="primary" onClick={() => void save()} loading={saving} data-testid="sms-save">{t('pt.sms.save')}</Button>
                        </StickyBar>
                    ) : null}
                </div>
            )}
        </AppLayout>
    );
}
