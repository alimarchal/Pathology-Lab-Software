import { useCallback, useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import { Copy, Download, ExternalLink, Link2, MessageCircle, RefreshCw, Send, Unlock } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { useConfirm } from '@/components/form';
import { Badge, Button, Card, CardHeader, Checkbox, Input, Select, Sheet, useToast } from '@/components/ui';
import { StatusBadge, useLabError } from '@/components/lab/badges';
import { ReportPrintMenu } from '@/components/print/ReportPrintMenu';
import { ReportList } from '@/components/reports/ReportList';
import { ReleaseBadge } from '@/components/lab/ReleaseBadge';
import type { ReportRow } from '@/lib/lab/types';
import { useFeature, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';

interface Detail extends ReportRow {
    amendment_reason: string | null;
    release_note: string | null;
    verification_url: string | null;
    versions: Array<{ id: string; version: number; status: string; report_no: string; generated_at: string | null }>;
}
interface Delivery {
    id: string;
    channel: string;
    mode: string;
    recipient: string | null;
    status: string;
    attempts: number;
    last_error: string | null;
    next_retry_at: string | null;
    read_at?: string | null;
    auto?: boolean;
    created_at: string;
    token: { id: string; expires_at: string | null; revoked: boolean; locked: boolean; access_count: number } | null;
}

interface WaMeta { cloud: boolean; auto_mode: string; waiting: number }

const ALL_CHANNELS = ['whatsapp', 'email', 'sms', 'print', 'portal'] as const;

export default function ReportShow({ reportId }: { reportId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const confirm = useConfirm();
    const { can } = usePermission();
    const waOn = useFeature('whatsapp');
    const CHANNELS = ALL_CHANNELS.filter((c) => c !== 'whatsapp' || waOn);   // WhatsApp off = not offered at all
    const [r, setR] = useState<Detail | null>(null);
    const [deliveries, setDeliveries] = useState<Delivery[]>([]);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [pdfKey, setPdfKey] = useState(0);
    const [send, setSend] = useState(false);
    const [override, setOverride] = useState<string | null>(null);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState<string | null>(null);
    const [wa, setWa] = useState<WaMeta | null>(null);
    const [secret, setSecret] = useState<{ pin: string | null; wa: string | null } | null>(null);
    const [form, setForm] = useState({ channel: (waOn ? 'whatsapp' : 'email') as (typeof ALL_CHANNELS)[number], recipient: '', mode: 'link', via: 'link', pin: false, require_dob: true, expires_days: '30' });

    const load = useCallback(() => {
        api.get<{ data: Detail }>(`/reports/${reportId}`).then((x) => setR(x.data)).catch((e: unknown) => setLoadError(err(e)));
        if (can('reports.view')) api.get<{ data: Delivery[]; whatsapp?: WaMeta }>(`/reports/${reportId}/deliveries`).then((x) => { setDeliveries(x.data); setWa(x.whatsapp ?? null); }).catch(() => undefined);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [reportId]);
    useEffect(load, [load]);

    // `?send=whatsapp|email` (from the report cards) opens the send sheet with that channel ready
    useEffect(() => {
        if (!r || !can('reports.deliver') || r.status !== 'final' || r.held) return;
        const want = new URLSearchParams(window.location.search).get('send');
        if (want !== 'email' && !(want === 'whatsapp' && waOn)) return;
        setForm((f) => ({ ...f, channel: want }));
        setSend(true);
        window.history.replaceState(window.history.state, '', window.location.pathname);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [r?.id]);

    const run = async (name: string, fn: () => Promise<void>) => {
        setBusy(name);
        try {
            await fn();
        } catch (e) {
            if (name === 'release' && e instanceof HttpError && e.status === 409 && can('reports.release_unpaid')) {
                setOverride(e.message);
            } else toast.error(err(e));
        } finally {
            setBusy(null);
        }
    };

    const release = (withReason?: string) => run('release', async () => {
        await api.post(`/reports/${reportId}/release`, withReason ? { reason: withReason } : {});
        toast.success(t('lab.reports.releasedToast'));
        setOverride(null);
        setReason('');
        load();
    });
    const regenerate = () => run('regen', async () => {
        await api.post(`/reports/${reportId}/regenerate`);
        toast.success(t('lab.reports.regenerated'));
        setPdfKey((k) => k + 1);
        load();
    });
    const reissue = async () => {
        const c = await confirm({ title: t('lab.reports.reissueTitle'), description: t('lab.reports.reissueDesc'), confirmLabel: t('lab.reports.reissue') });
        if (!c.confirmed) return;
        await run('link', async () => {
            await api.post(`/reports/${reportId}/verification-link`);
            toast.success(t('lab.reports.reissued'));
            load();
        });
    };
    const deliver = () => run('deliver', async () => {
        const body: Record<string, unknown> = { channel: form.channel, pin: form.pin, require_dob: form.require_dob, expires_days: Number(form.expires_days) || 30 };
        if (form.recipient.trim()) body.recipient = form.recipient.trim();
        if (form.channel === 'email') body.mode = form.mode;
        if (form.channel === 'whatsapp') body.via = form.via;
        if (form.channel === 'whatsapp' && form.via === 'pdf') {
            await api.post(`/reports/${reportId}/whatsapp`, { content: 'pdf', ...(form.recipient.trim() ? { recipient: form.recipient.trim() } : {}) });
            setSend(false);
            toast.success(t('lab.delivery.sent'));
            load();
            return;
        }
        const res = await api.post<{ data: Delivery; wa_url?: string | null; pin?: string | null }>(`/reports/${reportId}/deliveries`, body);
        setSend(false);
        setSecret(res.pin || res.wa_url ? { pin: res.pin ?? null, wa: res.wa_url ?? null } : null);
        toast.success(t('lab.delivery.sent'));
        if (res.wa_url) window.open(res.wa_url, '_blank', 'noopener');
        load();
    });
    const retry = (d: Delivery) => run('retry', async () => {
        await api.post(`/report-deliveries/${d.id}/retry`);
        toast.success(t('lab.delivery.retried'));
        load();
    });
    const revoke = async (d: Delivery) => {
        if (!d.token) return;
        const c = await confirm({ title: t('lab.delivery.revokeTitle'), danger: true });
        if (!c.confirmed) return;
        await run('revoke', async () => {
            await api.delete(`/report-tokens/${d.token?.id}`);
            toast.success(t('lab.delivery.revoked'));
            load();
        });
    };
    const copy = async (text: string) => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(t('lab.delivery.copied'));
        } catch {
            toast.error(t('common.error'));
        }
    };

    if (loadError) return <AppLayout title={t('lab.reports.title')}><p role="alert" className="text-danger">{loadError}</p></AppLayout>;
    if (!r) return <AppLayout title={t('lab.reports.title')}><p className="text-ink-3">{t('common.loading')}…</p></AppLayout>;

    return (
        <AppLayout title={`${t('lab.reports.title')} · ${r.report_no}`} wide>
            <Head title={r.report_no} />
            <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_400px]">
                <Card className="no-print overflow-hidden">
                    {can('reports.print') ? (
                        <iframe key={pdfKey} title={t('lab.reports.previewTitle', { no: r.report_no })} src={`/reports/${r.id}/pdf`} className="h-[78vh] w-full bg-surface-2" data-testid="report-pdf" />
                    ) : <p className="p-6 text-ink-3">{t('lab.reports.noPreview')}</p>}
                </Card>
                <div className="flex flex-col gap-4">
                    <Card className="p-5">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="text-[17px] font-semibold">{r.group_label ? <>{r.group_label} <span className="ltr-iso font-mono text-[14px] font-normal text-ink-3">{r.report_no}</span></> : <span className="ltr-iso">{r.report_no}</span>}</h2>
                            <StatusBadge status={r.status} /><ReleaseBadge r={r} />
                            {r.is_partial ? <Badge tone="warning">{t('lab.reports.partial')}</Badge> : null}
                        </div>
                        <p className="mt-1 text-[14px] text-ink-2">{r.patient?.name} <span className="ltr-iso text-ink-3">{r.patient?.mrn}</span></p>
                        <p className="text-[13px] text-ink-3">v{r.version} · {formatDate(r.generated_at, true)}{r.pages ? ` · ${t('lab.reports.pagesN', { n: r.pages })}` : ''}</p>
                        {r.amendment_reason ? <p className="mt-2 rounded-lg bg-warning-soft px-3 py-1.5 text-[13px] text-warning">{t('lab.reports.amendedBecause', { reason: r.amendment_reason })}</p> : null}
                        <div className="mt-4 flex flex-wrap gap-2">
                            {r.held && can('reports.deliver') ? <Button variant="primary" icon={<Unlock className="size-4" aria-hidden />} loading={busy === 'release'} onClick={() => void release()} data-testid="release">{t('lab.reports.release')}</Button> : null}
                            {r.status === 'final' && !r.held && can('reports.deliver') ? <Button variant="primary" icon={<Send className="size-4" aria-hidden />} onClick={() => setSend(true)} data-testid="send">{t('lab.delivery.send')}</Button> : null}
                            <ReportPrintMenu reportId={r.id} />
                            {can('reports.print') ? <a href={`/reports/${r.id}/download`} className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-4 text-sm font-medium text-ink shadow-sm hover:bg-hover"><Download className="size-4" aria-hidden />{t('lab.reports.download')}</a> : null}
                            {r.status === 'final' && can('reports.sign') ? <Button icon={<RefreshCw className="size-4" aria-hidden />} loading={busy === 'regen'} onClick={() => void regenerate()}>{t('lab.reports.regenerate')}</Button> : null}
                        </div>
                    </Card>

                    {r.verification_url ? (
                        <Card className="p-5">
                            <h3 className="flex items-center gap-2 text-[15px] font-semibold"><Link2 className="size-4" aria-hidden />{t('lab.reports.verifyLink')}</h3>
                            <p className="mt-1 break-all text-[13px] text-ink-2 ltr-iso" data-testid="verify-url">{r.verification_url}</p>
                            <div className="mt-3 flex flex-wrap gap-2">
                                <Button size="sm" icon={<Copy className="size-4" aria-hidden />} onClick={() => void copy(r.verification_url ?? '')}>{t('lab.delivery.copy')}</Button>
                                <a href={r.verification_url} target="_blank" rel="noopener noreferrer" className="inline-flex h-8 items-center gap-1.5 rounded-[10px] bg-surface px-3 text-[13px] font-medium shadow-sm hover:bg-hover"><ExternalLink className="size-4" aria-hidden />{t('lab.reports.openPublic')}</a>
                                {can('reports.sign') ? <Button size="sm" variant="ghost" loading={busy === 'link'} onClick={() => void reissue()}>{t('lab.reports.reissue')}</Button> : null}
                            </div>
                        </Card>
                    ) : null}

                    {r.versions.length > 1 ? (
                        <Card>
                            <CardHeader title={t('lab.reports.versions')} />
                            <ul className="px-6 pb-4 text-[13px]">{r.versions.map((v) => <li key={v.id} className="flex items-center justify-between border-t border-line py-2"><a className="text-accent hover:underline" href={`/reports/view/${v.id}`}>v{v.version} <span className="ltr-iso">{v.report_no}</span></a><StatusBadge status={v.status} /></li>)}</ul>
                        </Card>
                    ) : null}

                    <Card>
                        <CardHeader title={t('lab.delivery.title')} />
                        {wa && wa.auto_mode !== 'off' && !wa.cloud ? <p role="status" className="mx-6 mb-3 rounded-xl bg-warning-soft px-3 py-2 text-[13px] text-ink" data-testid="wa-offline">{t('ig.rep.notConnected')}</p> : null}
                        {wa && wa.waiting > 0 ? <p role="status" className="mx-6 mb-3 rounded-xl bg-warning-soft px-3 py-2 text-[13px] text-ink" data-testid="wa-waiting">{t('ig.rep.waiting', { n: wa.waiting })}</p> : null}
                        {deliveries.length === 0 ? <p className="px-6 pb-5 text-[13px] text-ink-3">{t('lab.delivery.none')}</p> : (
                            <ul className="px-6 pb-4" data-testid="deliveries">
                                {deliveries.map((d) => (
                                    <li key={d.id} className="border-t border-line py-2.5 text-[13px]">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="inline-flex items-center gap-1 font-medium">{d.channel === 'whatsapp' ? <MessageCircle className="size-4" aria-hidden /> : null}{t(`lab.channel.${d.channel}` as 'lab.channel.email')}</span>
                                            <Badge tone={d.status === 'failed' ? 'danger' : d.status === 'queued' ? 'warning' : 'success'}>{t(`lab.delivery.s.${d.status}` as 'lab.delivery.s.sent')}</Badge>
                                            {d.read_at ? <Badge tone="success">{t('ig.rep.read')}</Badge> : null}
                                            {d.auto ? <Badge tone="neutral">{t('ig.rep.auto')}</Badge> : null}
                                            <span className="ltr-iso text-ink-3">{d.recipient ?? ''}</span>
                                        </div>
                                        <div className="mt-0.5 text-ink-3">{formatDate(d.created_at, true)} · {t('lab.delivery.attempts', { n: d.attempts })}{d.token ? ` · ${t('lab.delivery.opened', { n: d.token.access_count })}${d.token.revoked ? ` · ${t('lab.delivery.revokedTag')}` : ''}` : ''}</div>
                                        {d.last_error ? <div className="mt-0.5 text-danger">{d.last_error}</div> : null}
                                        <div className="mt-1.5 flex gap-1.5">
                                            {d.status === 'failed' && ['email', 'sms', 'whatsapp'].includes(d.channel) && can('reports.deliver') ? <Button size="sm" onClick={() => void retry(d)}>{t('common.retry')}</Button> : null}
                                            {d.token && !d.token.revoked && can('reports.deliver') ? <Button size="sm" variant="ghost" onClick={() => void revoke(d)}>{t('lab.delivery.revoke')}</Button> : null}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                </div>
            </div>
            <div className="no-print mt-4"><ReportList orderId={r.order_id} currentId={r.id} title={t('ui.rep.others')} minCount={2} reloadKey={pdfKey} /></div>

            <Sheet
                open={send} onClose={() => setSend(false)} placement="right" title={t('lab.delivery.send')} description={t('lab.delivery.sendDesc')}
                footer={<><Button onClick={() => setSend(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy === 'deliver'} onClick={() => void deliver()} data-testid="deliver-go">{form.channel === 'whatsapp' && form.via === 'link' ? t('lab.delivery.openWa') : t('lab.delivery.send')}</Button></>}
            >
                <div className="flex flex-col gap-3">
                    <Select label={t('lab.delivery.channel')} value={form.channel} onChange={(e) => setForm({ ...form, channel: e.target.value as typeof form.channel })} options={CHANNELS.map((c) => ({ value: c, label: t(`lab.channel.${c}` as 'lab.channel.email') }))} data-testid="channel" />
                    {['whatsapp', 'email', 'sms'].includes(form.channel) ? <Input label={t('lab.delivery.recipient')} value={form.recipient} onChange={(e) => setForm({ ...form, recipient: e.target.value })} hint={t('lab.delivery.recipientHint')} /> : null}
                    {form.channel === 'whatsapp' ? <Select label={t('lab.delivery.via')} value={form.via} onChange={(e) => setForm({ ...form, via: e.target.value })} options={[{ value: 'link', label: t('lab.delivery.viaLink') }, { value: 'api', label: t('lab.delivery.viaApi') }, ...(wa?.cloud ? [{ value: 'pdf', label: t('ig.rep.viaPdf') }] : [])]} /> : null}
                    {form.channel === 'email' ? <Select label={t('lab.delivery.mode')} value={form.mode} onChange={(e) => setForm({ ...form, mode: e.target.value })} options={[{ value: 'link', label: t('lab.delivery.modeLink') }, { value: 'attachment', label: t('lab.delivery.modeAttach') }]} /> : null}
                    {['whatsapp', 'email', 'sms'].includes(form.channel) ? (
                        <>
                            <Checkbox label={t('lab.delivery.requireDob')} checked={form.require_dob} onChange={(e) => setForm({ ...form, require_dob: e.target.checked })} />
                            <Checkbox label={t('lab.delivery.pin')} hint={t('lab.delivery.pinHint')} checked={form.pin} onChange={(e) => setForm({ ...form, pin: e.target.checked })} />
                            <Input label={t('lab.delivery.expires')} type="number" min={1} max={365} value={form.expires_days} onChange={(e) => setForm({ ...form, expires_days: e.target.value })} />
                        </>
                    ) : null}
                </div>
            </Sheet>
            <Sheet
                open={override !== null} onClose={() => setOverride(null)} placement="center" title={t('lab.reports.unpaidTitle')} description={override ?? undefined}
                footer={<><Button onClick={() => setOverride(null)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy === 'release'} onClick={() => void release(reason)} data-testid="release-override">{t('lab.reports.releaseAnyway')}</Button></>}
            >
                <Input label={t('lab.reports.overrideReason')} value={reason} onChange={(e) => setReason(e.target.value)} hint={t('lab.amend.reasonHint')} data-autofocus />
            </Sheet>
            <Sheet open={secret !== null} onClose={() => setSecret(null)} placement="center" title={t('lab.delivery.sentTitle')} footer={<Button variant="primary" onClick={() => setSecret(null)}>{t('common.close')}</Button>}>
                <div className="flex flex-col gap-3 text-sm">
                    {secret?.pin ? <div className="rounded-xl bg-warning-soft p-4"><p className="font-semibold">{t('lab.delivery.pinOnce')}</p><p className="mt-1 text-[28px] font-bold tracking-[0.3em] tabular-nums ltr-iso" data-testid="pin-once">{secret.pin}</p></div> : null}
                    {secret?.wa ? <a href={secret.wa} target="_blank" rel="noopener noreferrer" className="inline-flex h-9 items-center justify-center gap-2 rounded-[10px] bg-accent-solid px-4 font-medium text-white"><MessageCircle className="size-4" aria-hidden />{t('lab.delivery.openWa')}</a> : null}
                </div>
            </Sheet>
        </AppLayout>
    );
}
