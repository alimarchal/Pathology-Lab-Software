import { useCallback, useEffect, useState } from 'react';
import { Copy, KeyRound, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AsyncSelect, FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, Skeleton, Table, Tabs, Textarea, useToast, type Tone } from '@/components/ui';
import { Section, SpecField, StickyBar, useUnsavedGuard, useUrlTab, type FieldSpec } from '@/components/admin/kit';
import { A, endpointLoaderForParams, trimNumber, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { formatDate, isoDate } from '@/lib/format';
import { MachineConnect } from '@/components/analyzer/MachineConnect';
import { ConnectionSection, ModeSection, ProfileSection, type DeptMode, type Mode } from '@/pages/Admin/Instruments/Analyzer';

interface Map { id: string; analyzer_code: string; multiplier: string; is_active: boolean; parameter_id: string; parameter: string; parameter_code: string; test: string }
interface Detail { id: string; code: string; name: string; branch: string | null; department_id: string | null; status: string; interface_type: string; is_active: boolean; calibration_due_on: string | null; installed_on: string | null; manufacturer: string | null; model: string | null; serial_no: string | null; has_key: boolean; api_key_id: string | null; api_key_rotated_at: string | null; last_message_at: string | null; maps: Map[]; analyzer_mode: Mode | null; effective_mode: Mode; profile_id: string | null; tcp_port: number | null; tcp_allowed_ips: string | null; image_kind: string | null; drop_folder: string | null }
interface Log { id: string; kind: string; performed_on: string; vendor: string | null; description: string | null; cost: string; downtime_hours: string; next_due_on: string | null }

const TABS = ['details', 'connection', 'codes', 'maintenance'] as const;
const STATUS_TONE: Record<string, Tone> = { active: 'success', maintenance: 'warning', retired: 'neutral' };

export default function InstrumentShow({ instrumentId }: { instrumentId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const manage = can('instruments.manage');
    const [d, setD] = useState<Detail | null>(null);
    const [draft, setDraft] = useState<Record<string, unknown>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [secret, setSecret] = useState<{ api_key_id: string; api_secret: string } | null>(null);
    const [logs, setLogs] = useState<Log[]>([]);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);
    const [depts, setDepts] = useState<DeptMode[]>([]);
    const [logOpen, setLogOpen] = useState(false);
    const [tab, setTab] = useUrlTab(TABS, 'details');
    useUnsavedGuard(dirty);
    const load = useCallback(async () => {
        const r = await api.get<{ data: Detail }>(`${A}/instruments/${instrumentId}`);
        setD(r.data);
        setDraft({ name: r.data.name, code: r.data.code, department_id: r.data.department_id, status: r.data.status, interface_type: r.data.interface_type, manufacturer: r.data.manufacturer ?? '', model: r.data.model ?? '', serial_no: r.data.serial_no ?? '', installed_on: r.data.installed_on, calibration_due_on: r.data.calibration_due_on, analyzer_mode: r.data.analyzer_mode, tcp_port: r.data.tcp_port, tcp_allowed_ips: r.data.tcp_allowed_ips, image_kind: r.data.image_kind });
        setDirty(false);
        const l = await api.get<{ data: Log[] }>(`${A}/instruments/${instrumentId}/maintenance`);
        setLogs(l.data);
    }, [instrumentId]);
    useEffect(() => { void load(); }, [load]);
    useEffect(() => { api.get<Envelope<DeptMode[]>>(`${A}/instruments/department-modes`).then((r) => setDepts(r.data)).catch(() => undefined); }, []);
    if (!d) return <AppLayout title={t('ad.settings.i.instruments')}><Skeleton className="h-96 w-full" /></AppLayout>;

    const spec = (key: string, label: string, type: FieldSpec['type'], extra: Partial<FieldSpec> = {}) => <SpecField spec={{ key, label, type, ...extra }} value={draft[key]} onChange={(v) => { setDraft({ ...draft, [key]: v }); setDirty(true); }} error={errors[key]} disabled={!manage} />;
    const save = async () => {
        setBusy(true); setErrors({}); setFormError(null);
        try { await api.patch(`${A}/instruments/${instrumentId}`, { ...draft, manufacturer: draft.manufacturer || null, model: draft.model || null, serial_no: draft.serial_no || null }); toast.success(t('ad.saved')); await load(); } catch (e) {
            if (e instanceof HttpError && e.status === 422) { setErrors(e.firstErrors); setTab(Object.keys(e.firstErrors).some((k) => ['interface_type', 'tcp_port', 'tcp_allowed_ips', 'image_kind'].includes(k)) ? 'connection' : 'details'); setFormError(t('ad.fixErrors')); } else setFormError(e instanceof Error ? e.message : t('common.error'));
        } finally { setBusy(false); }
    };
    const rotate = async () => {
        const c = await confirm({ title: d.has_key ? t('ad.ins.rotateTitle') : t('ad.ins.createKeyTitle'), description: d.has_key ? t('ad.ins.rotateBody') : t('ad.ins.createKeyBody'), confirmLabel: d.has_key ? t('ad.ins.rotate') : t('ad.ins.createKey'), danger: d.has_key });
        if (!c.confirmed) return;
        const r = await api.post<Envelope<{ api_key_id: string; api_secret: string }>>(`${A}/instruments/${instrumentId}/rotate-key`);
        setSecret(r.data);
        await load();
    };
    const revoke = async () => {
        const c = await confirm({ title: t('ad.ins.revokeTitle'), description: t('ad.ins.revokeBody'), danger: true, confirmLabel: t('ad.ins.revoke') });
        if (c.confirmed) { await api.delete(`${A}/instruments/${instrumentId}/key`); await load(); }
    };
    return (
        <AppLayout
            title={d.name}
            crumbs={[{ label: t('ad.settings.i.instruments'), href: '/instruments' }, { label: d.name }]}
            subtitle={<span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                <span className="ltr-iso font-medium text-ink-2">{d.code}</span><Badge tone={STATUS_TONE[d.status] ?? 'neutral'}>{t(`ad.ins.st.${d.status}` as MessageKey)}</Badge>
                {d.last_message_at ? <span>{t('mc.ins.lastSeen', { at: formatDate(d.last_message_at, true) })}</span> : null}
                {d.calibration_due_on ? <span>· {t('mc.ins.calDue', { date: formatDate(d.calibration_due_on) })}</span> : null}
            </span>}
        >
            <div className="no-print mb-4"><Tabs items={[{ key: 'details', label: t('ad.ins.details') }, { key: 'connection', label: t('ad.ins.iface') }, { key: 'codes', label: t('mc.ins.codes'), count: d.maps.length }, { key: 'maintenance', label: t('ad.ins.maintenance') }]} value={tab} onChange={setTab} /></div>
            <div className="flex flex-col gap-5">
                <FormAlert message={formError} />
                {tab === 'details' ? (
                    <>
                        <Section title={t('ad.ins.details')}>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                                {spec('name', t('ad.f.name'), 'text', { required: true })}{spec('code', t('ad.f.code'), 'text', { required: true, upper: true })}
                                {spec('department_id', t('ad.f.department'), 'lookup', { lookup: 'departments' })}
                                {spec('status', t('ad.status'), 'select', { options: ['active', 'maintenance', 'retired'].map((s) => ({ value: s, label: t(`ad.ins.st.${s}` as MessageKey) })) })}
                                {spec('manufacturer', t('ad.f.manufacturer'), 'text')}{spec('model', t('ad.ins.model'), 'text')}{spec('serial_no', t('ad.ins.serial'), 'text')}
                                {spec('installed_on', t('ad.ins.installed'), 'date')}{spec('calibration_due_on', t('ad.ins.calDue'), 'date')}
                            </div>
                        </Section>
                        <ModeSection value={(draft.analyzer_mode as Mode | null) ?? null} disabled={!manage} onChange={(v) => { setDraft({ ...draft, analyzer_mode: v }); setDirty(true); }}
                            inheritedMode={depts.find((x) => x.id === (draft.department_id as string | null))?.analyzer_mode ?? 'manual_only'}
                            effective={(draft.analyzer_mode as Mode | null) ?? depts.find((x) => x.id === (draft.department_id as string | null))?.analyzer_mode ?? 'manual_only'} />
                    </>
                ) : null}

                {tab === 'connection' ? (
                    <>
                        <MachineConnect instrumentId={instrumentId} instrumentName={d.name} instrumentCode={d.code} manage={manage} onMapped={() => void load()} />
                        <ConnectionSection draft={draft} errors={errors} disabled={!manage} dropFolder={d.drop_folder} interfaceType={String(draft.interface_type)} set={(k, v) => { setDraft({ ...draft, [k]: v }); setDirty(true); }}
                            lead={spec('interface_type', t('ad.ins.iface'), 'select', { options: ['none', 'astm', 'hl7', 'file'].map((s) => ({ value: s, label: t(`ad.ins.if.${s}` as MessageKey) })), hint: t('ad.ins.ifaceHint') })} />
                        {manage || d.has_key ? (
                            <Section title={t('mc.ins.key')} hint={t('ad.ins.connectionHint')}>
                                <div className="flex flex-wrap items-center justify-between gap-3 text-[13px]">
                                    <p className="min-w-0"><span className="ltr-iso font-medium text-ink">{d.api_key_id ?? t('ad.ins.noKey')}</span>{d.api_key_rotated_at ? <span className="text-ink-3"> · {t('ad.ins.rotated')} {formatDate(d.api_key_rotated_at, true)}</span> : null}</p>
                                    {manage ? <div className="flex flex-wrap gap-2">{d.has_key ? <Button variant="ghost" className="text-danger" onClick={() => void revoke()}>{t('ad.ins.revoke')}</Button> : null}<Button icon={<KeyRound className="size-4" aria-hidden />} onClick={() => void rotate()} data-testid="rotate-key">{d.has_key ? t('ad.ins.rotate') : t('ad.ins.createKey')}</Button></div> : null}
                                </div>
                            </Section>
                        ) : null}
                    </>
                ) : null}

                {tab === 'codes' ? (
                    <>
                        <Section title={t('ad.ins.mapTitle')} hint={t('ad.ins.mapHint')}><Maps instrumentId={instrumentId} maps={d.maps} manage={manage} onChanged={() => void load()} /></Section>
                        <ProfileSection instrumentId={instrumentId} profileId={d.profile_id} manage={manage} onApplied={() => void load()} />
                    </>
                ) : null}

                {tab === 'maintenance' ? (
                    <Section title={t('ad.ins.maintenance')} action={can('instruments.maintain') ? <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setLogOpen(true)}>{t('ad.ins.logWork')}</Button> : undefined}>
                        {logs.length === 0 ? <p className="text-[13px] text-ink-3">{t('ad.ins.noLogs')}</p> : (
                            <ul className="-my-2 divide-y divide-line">
                                {logs.map((l) => (
                                    <li key={l.id} className="flex flex-wrap items-start justify-between gap-3 py-2.5 text-[13px]">
                                        <span className="min-w-0"><Badge>{t(`ad.ins.kind.${l.kind}` as MessageKey)}</Badge> <span className="ms-2">{formatDate(l.performed_on)}</span>{l.vendor ? <span className="text-ink-3"> · {l.vendor}</span> : null}{l.description ? <span className="mt-0.5 block text-ink-2">{l.description}</span> : null}</span>
                                        {l.next_due_on ? <span className="text-ink-3">{t('ad.ins.nextDue', { date: formatDate(l.next_due_on) })}</span> : null}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>
                ) : null}
            </div>
            {manage && (dirty || tab === 'details' || tab === 'connection') ? <StickyBar note={dirty ? <span role="status">{t('ad.unsaved')}</span> : <span className="text-ink-3">{t('ad.allSaved')}</span>}><Button variant="primary" loading={busy} disabled={!dirty} onClick={() => void save()} data-testid="ins-detail-save">{t('common.save')}</Button></StickyBar> : null}
            {secret ? <SecretSheet secret={secret} onClose={() => setSecret(null)} /> : null}
            {logOpen ? <LogSheet instrumentId={instrumentId} onClose={() => setLogOpen(false)} onSaved={() => { setLogOpen(false); void load(); }} /> : null}
        </AppLayout>
    );
}

/** The secret is displayed exactly once, right after creation; it is never fetched again. */
function SecretSheet({ secret, onClose }: { secret: { api_key_id: string; api_secret: string }; onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [ack, setAck] = useState(false);
    const copy = async (v: string) => { try { await navigator.clipboard.writeText(v); toast.success(t('ad.copied')); } catch { toast.error(t('common.error')); } };
    return (
        <Sheet open onClose={() => (ack ? onClose() : toast.error(t('ad.ins.ackFirst')))} placement="center" title={t('ad.ins.secretTitle')} description={t('ad.ins.secretBody')} footer={<Button variant="primary" onClick={() => (ack ? onClose() : toast.error(t('ad.ins.ackFirst')))} data-testid="secret-done">{t('ad.ins.secretDone')}</Button>}>
            <div className="flex w-[min(90vw,520px)] flex-col gap-4">
                {[[t('ad.ins.keyId'), secret.api_key_id], [t('ad.ins.secret'), secret.api_secret]].map(([label, v]) => (
                    <div key={label}>
                        <p className="mb-1 text-[13px] font-medium text-ink-2">{label}</p>
                        <div className="flex items-center gap-2"><code className="ltr-iso min-w-0 flex-1 rounded-lg bg-surface-2 px-3 py-2 font-mono text-[13px] break-all select-all" data-testid={label === t('ad.ins.secret') ? 'secret-value' : undefined}>{v}</code><Button aria-label={t('ad.copy')} icon={<Copy className="size-4" aria-hidden />} onClick={() => void copy(v!)} /></div>
                    </div>
                ))}
                <label className="flex items-start gap-2.5 text-sm text-ink"><input type="checkbox" className="mt-0.5 size-[18px] accent-[var(--accent)]" checked={ack} onChange={(e) => setAck(e.target.checked)} data-testid="secret-ack" />{t('ad.ins.secretAck')}</label>
            </div>
        </Sheet>
    );
}

function Maps({ instrumentId, maps, manage, onChanged }: { instrumentId: string; maps: Map[]; manage: boolean; onChanged: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [param, setParam] = useState<{ value: string; label: string } | null>(null);
    const [code, setCode] = useState('');
    const [mult, setMult] = useState('1');
    const [err, setErr] = useState<string | null>(null);
    const add = async () => {
        setErr(null);
        try { await api.post(`${A}/instruments/${instrumentId}/maps`, { parameter_id: param?.value, analyzer_code: code, multiplier: Number(mult) || 1 }); setParam(null); setCode(''); setMult('1'); onChanged(); } catch (e) { setErr(e instanceof HttpError ? (Object.values(e.firstErrors)[0] ?? e.message) : t('common.error')); }
    };
    const remove = async (id: string) => { try { await api.delete(`${A}/instruments/maps/${id}`); onChanged(); } catch (e) { toast.error(e instanceof Error ? e.message : t('common.error')); } };
    return (
        <div className="flex flex-col gap-4">
            {maps.length === 0 ? <p className="text-[13px] text-ink-3">{t('ad.ins.noMaps')}</p> : (
                <div className="-mx-4 -mt-4 sm:-mx-5 sm:-mt-5" data-testid="maps">
                    <Table<Map> caption={t('ad.ins.mapTitle')} maxHeight="24rem" rows={maps} rowKey={(m) => m.id} columns={[
                        { key: 'code', header: t('ad.ins.analyzerCode'), cell: (m) => <span className="ltr-iso font-mono">{m.analyzer_code}</span> },
                        { key: 'param', header: t('ad.ins.lisParam'), cell: (m) => <span className="font-medium">{m.parameter}</span> },
                        { key: 'test', header: t('ad.cat.test'), cell: (m) => m.test },
                        { key: 'mult', header: t('ad.ins.multiplier'), align: 'right', cell: (m) => (Number(m.multiplier) !== 1 ? `×${trimNumber(m.multiplier)}` : '') },
                        { key: 'rm', header: '', align: 'right', cell: (m) => (manage ? <Button size="sm" variant="ghost" aria-label={`${t('ad.remove')}: ${m.analyzer_code}`} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void remove(m.id)} /> : null) },
                    ]} />
                </div>
            )}
            {manage ? (
                <div className="border-t border-line pt-4">
                    <FormAlert message={err} />
                    <div className="grid grid-cols-1 items-end gap-3 md:grid-cols-[1fr_160px_120px_auto]">
                        <AsyncSelect label={t('ad.ins.lisParam')} value={param} onChange={setParam} loader={endpointLoaderForParams} minChars={1} />
                        <Input label={t('ad.ins.analyzerCode')} value={code} onChange={(e) => setCode(e.target.value)} hint={t('ad.ins.analyzerCodeHint')} />
                        <Input label={t('ad.ins.multiplier')} type="number" step="any" value={mult} onChange={(e) => setMult(e.target.value)} />
                        <Button className="h-10 md:mb-[22px]" disabled={!param || !code} onClick={() => void add()} data-testid="map-add">{t('ad.add')}</Button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}

function LogSheet({ instrumentId, onClose, onSaved }: { instrumentId: string; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const [f, setF] = useState({ kind: 'preventive', performed_on: isoDate(new Date()), vendor: '', description: '', cost: '', downtime_hours: '', next_due_on: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const save = async () => {
        setBusy(true); setErrors({});
        try { await api.post(`${A}/instruments/${instrumentId}/maintenance`, { ...f, vendor: f.vendor || null, description: f.description || null, cost: f.cost === '' ? 0 : Number(f.cost), downtime_hours: f.downtime_hours === '' ? 0 : Number(f.downtime_hours), next_due_on: f.next_due_on || null }); onSaved(); } catch (e) { if (e instanceof HttpError) setErrors(e.firstErrors); } finally { setBusy(false); }
    };
    const set = (k: string, v: string) => setF((x) => ({ ...x, [k]: v }));
    return (
        <Sheet open onClose={onClose} title={t('ad.ins.logWork')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()}>{t('common.save')}</Button></>}>
            <div className="flex flex-col gap-4">
                <Select label={t('ad.ins.kind')} value={f.kind} onChange={(e) => set('kind', e.target.value)} options={['preventive', 'corrective', 'calibration', 'verification'].map((k) => ({ value: k, label: t(`ad.ins.kind.${k}` as MessageKey) }))} />
                <Input label={t('ad.ins.performedOn')} type="date" value={f.performed_on} error={errors.performed_on} onChange={(e) => set('performed_on', e.target.value)} />
                <Input label={t('ad.ins.vendor')} value={f.vendor} onChange={(e) => set('vendor', e.target.value)} />
                <Textarea label={t('ad.f.description')} value={f.description} onChange={(e) => set('description', e.target.value)} />
                <div className="grid grid-cols-2 gap-3"><Input label={t('ad.f.cost')} type="number" step="any" value={f.cost} onChange={(e) => set('cost', e.target.value)} /><Input label={t('ad.ins.downtime')} type="number" step="any" value={f.downtime_hours} onChange={(e) => set('downtime_hours', e.target.value)} /></div>
                <Input label={t('ad.ins.nextDueOn')} type="date" value={f.next_due_on} error={errors.next_due_on} onChange={(e) => set('next_due_on', e.target.value)} hint={f.kind === 'calibration' ? t('ad.ins.calHint') : undefined} />
            </div>
        </Sheet>
    );
}
