import { useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Copy, Plus, RefreshCw, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DateField, TimeField, MoneyInput, useConfirm } from '@/components/form';
import { Badge, Button, Card, CardHeader, Input, Select, Switch, Tabs, Textarea, useToast } from '@/components/ui';
import { HttpError, api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { aptType, dayLabel, today } from '@/lib/appointments';
import { APT_TYPES, type AptChannel, type AptResource, type AptSettings, type Blackout, type ScheduleWindow } from '@/types/appointments';

type ResourceFull = AptResource & { code?: string; zone_areas?: string | null; is_active?: boolean; sort_order?: number };
interface Props {
    settings: AptSettings;
    resources: ResourceFull[];
    schedules: ScheduleWindow[];
    blackouts: Blackout[];
    phlebotomists: Array<{ id: string; name: string }>;
}
type Section = 'hours' | 'resources' | 'closed' | 'online';
const DAYS = [1, 2, 3, 4, 5, 6, 0];
const base = '/settings/appointments';
const reload = () => router.reload({ preserveScroll: true } as Parameters<typeof router.reload>[0]);

export default function AppointmentSettings(p: Props) {
    const { t } = useI18n();
    const [tab, setTab] = useState<Section>('hours');
    return (
        <AppLayout title={t('apt.settings.title')}>
            <nav aria-label="breadcrumb" className="mb-4 flex items-center gap-2 text-[13px]">
                <Link href="/settings" className="font-medium text-accent hover:underline">{t('ad.settings.title')}</Link><span aria-hidden className="text-ink-3">/</span><span className="text-ink-2">{t('nav.appointments')}</span>
            </nav>
            <div className="mb-5"><Tabs<Section> items={[{ key: 'hours', label: t('apt.set.hours') }, { key: 'resources', label: t('apt.set.resources') }, { key: 'closed', label: t('apt.set.closed') }, { key: 'online', label: t('apt.set.online') }]} value={tab} onChange={setTab} /></div>
            {tab === 'hours' ? <Hours {...p} /> : null}
            {tab === 'resources' ? <Resources {...p} /> : null}
            {tab === 'closed' ? <Closed {...p} /> : null}
            {tab === 'online' ? <Online {...p} /> : null}
        </AppLayout>
    );
}

/** Switch with its visible label (the kit's Switch only carries an aria-label). */
function Toggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
    return (
        <div className="flex items-center gap-3">
            <Switch label={label} checked={checked} onChange={onChange} />
            <span aria-hidden className="text-[14px] text-ink">{label}</span>
        </div>
    );
}

function useSave() {
    const { t } = useI18n();
    const toast = useToast();
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const run = async (fn: () => Promise<unknown>, ok = t('ad.saved')) => {
        setBusy(true);
        setErr(null);
        try { await fn(); toast.success(ok); reload(); } catch (e) { setErr(e instanceof HttpError ? e.message : t('common.loadError')); } finally { setBusy(false); }
    };
    return { err, busy, run, setErr };
}

function Hours({ schedules, resources }: Props) {
    const { t } = useI18n();
    const [channel, setChannel] = useState<AptChannel>('lab');
    const [scope, setScope] = useState('');
    const { err, busy, run } = useSave();
    const scoped = resources.filter((r) => (channel === 'home' ? r.kind === 'route' : channel === 'imaging' ? r.kind !== 'route' : false));
    const initial = useMemo(() => schedules.filter((s) => s.channel === channel && s.collection_centre_id === null && (scope ? s.resource_id === scope : s.resource_id === null)), [schedules, channel, scope]);
    const [wins, setWins] = useState<ScheduleWindow[] | null>(null);
    const rows = wins ?? initial;
    const edit = (i: number, patch: Partial<ScheduleWindow>) => setWins(rows.map((w, k) => (k === i ? { ...w, ...patch } : w)));
    const add = (weekday: number) => setWins([...rows, { channel, collection_centre_id: null, resource_id: scope || null, weekday, opens_at: '09:00', closes_at: '17:00', slot_minutes: 15, capacity: 1, is_active: true }]);
    const pick = (c: AptChannel, s = '') => { setChannel(c); setScope(s); setWins(null); };
    return (
        <Card>
            <CardHeader title={t('apt.set.hours')} description={t('apt.set.hoursDesc')} />
            <div className="flex flex-wrap items-end gap-3 px-6 pb-4">
                <Tabs<AptChannel> items={[{ key: 'lab', label: t('apt.ch.lab') }, { key: 'home', label: t('apt.ch.home') }, { key: 'imaging', label: t('apt.ch.imaging') }]} value={channel} onChange={(c) => pick(c)} />
                {scoped.length > 0 ? <Select label={t('apt.set.scope')} value={scope} onChange={(e) => pick(channel, e.target.value)} options={[{ value: '', label: t('apt.set.scopeAll') }, ...scoped.map((r) => ({ value: r.id, label: r.name }))]} className="w-56" /> : null}
            </div>
            <div className="divide-y divide-line px-6 pb-4" data-testid="hours-grid">
                {DAYS.map((d) => {
                    const mine = rows.map((w, i) => ({ w, i })).filter((x) => x.w.weekday === d);
                    return (
                        <div key={d} className="flex flex-wrap items-start gap-3 py-3">
                            <div className="w-28 shrink-0 pt-2 text-[14px] font-medium text-ink">{t(`apt.day.${d}` as 'apt.day.0')}</div>
                            <div className="flex min-w-0 flex-1 flex-col gap-2">
                                {mine.length === 0 ? <p className="pt-2 text-[13px] text-ink-3">{t('apt.set.closedDay')}</p> : null}
                                {mine.map(({ w, i }) => (
                                    <div key={i} className="flex flex-wrap items-end gap-2">
                                        <div className="w-36"><TimeField label={t('apt.set.opens')} value={w.opens_at} onChange={(v) => edit(i, { opens_at: v })} /></div>
                                        <div className="w-36"><TimeField label={t('apt.set.closes')} value={w.closes_at} onChange={(v) => edit(i, { closes_at: v })} /></div>
                                        <div className="w-24"><Input label={t('apt.set.slotMin')} inputMode="numeric" value={String(w.slot_minutes)} onChange={(e) => edit(i, { slot_minutes: Number(e.target.value.replace(/\D/g, '')) || 0 })} /></div>
                                        <div className="w-24"><Input label={t('apt.set.capacity')} inputMode="numeric" value={String(w.capacity)} onChange={(e) => edit(i, { capacity: Number(e.target.value.replace(/\D/g, '')) || 0 })} /></div>
                                        <Button variant="ghost" aria-label={t('apt.remove')} onClick={() => setWins(rows.filter((_, k) => k !== i))} icon={<Trash2 className="size-4" aria-hidden />} />
                                    </div>
                                ))}
                            </div>
                            <Button size="sm" icon={<Plus className="size-3.5" aria-hidden />} onClick={() => add(d)}>{t('apt.set.addWindow')}</Button>
                        </div>
                    );
                })}
            </div>
            <div className="flex items-center justify-end gap-3 border-t border-line px-6 py-4">
                {err ? <p role="alert" className="me-auto text-[13px] text-danger">{err}</p> : null}
                <Button variant="primary" loading={busy} disabled={wins === null} data-testid="hours-save"
                    onClick={() => void run(() => api.put(`${base}/schedule`, { channel, resource_id: scope || null, collection_centre_id: null, windows: rows.map((w) => ({ weekday: w.weekday, opens_at: w.opens_at.slice(0, 5), closes_at: w.closes_at.slice(0, 5), slot_minutes: w.slot_minutes, capacity: w.capacity, is_active: w.is_active })) }).then(() => setWins(null)))}>{t('common.save')}</Button>
            </div>
        </Card>
    );
}

function Resources({ resources, phlebotomists }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const { err, busy, run, setErr } = useSave();
    const [draft, setDraft] = useState<Partial<ResourceFull> & { _id?: string } | null>(null);
    const kinds = [{ value: 'route', label: t('apt.kind.route') }, { value: 'modality', label: t('apt.kind.modality') }, { value: 'room', label: t('apt.kind.room') }];
    const save = () => run(async () => {
        const d = draft!;
        const body = { kind: d.kind, code: d.code, name: d.name, modality: d.kind === 'modality' ? d.modality || 'other' : null, capacity_per_slot: d.capacity_per_slot ?? 1, daily_capacity: d.daily_capacity || null, zone_areas: d.zone_areas || null, zone_charge: d.zone_charge ? Number(d.zone_charge) : 0, user_id: d.kind === 'route' ? d.user_id || null : null, is_active: d.is_active ?? true };
        if (d._id) await api.put(`${base}/resources/${d._id}`, body); else await api.post(`${base}/resources`, body);
        setDraft(null);
    });
    const remove = async (r: ResourceFull) => {
        const c = await confirm({ title: t('apt.set.removeResource', { name: r.name }), danger: true, confirmLabel: t('apt.remove') });
        if (c.confirmed) await run(() => api.delete(`${base}/resources/${r.id}`));
    };
    return (
        <Card>
            <CardHeader title={t('apt.set.resources')} description={t('apt.set.resourcesDesc')} action={<Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => { setErr(null); setDraft({ kind: 'route', capacity_per_slot: 1, is_active: true }); }} data-testid="resource-add">{t('apt.set.addResource')}</Button>} />
            {draft ? (
                <div className="mx-6 mb-4 grid gap-3 rounded-xl bg-surface-2 p-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="resource-form">
                    <Select label={t('apt.set.kind')} value={draft.kind ?? 'route'} onChange={(e) => setDraft({ ...draft, kind: e.target.value as ResourceFull['kind'] })} options={kinds} />
                    <Input label={t('apt.set.name')} value={draft.name ?? ''} onChange={(e) => setDraft({ ...draft, name: e.target.value })} required />
                    <Input label={t('apt.set.code')} value={draft.code ?? ''} onChange={(e) => setDraft({ ...draft, code: e.target.value })} required />
                    {draft.kind === 'modality' ? <Select label={t('apt.set.modality')} value={draft.modality ?? 'ultrasound'} onChange={(e) => setDraft({ ...draft, modality: e.target.value })} options={['ultrasound', 'xray', 'ecg', 'echo', 'doppler', 'ct', 'mri', 'other'].map((m) => ({ value: m, label: m }))} /> : null}
                    <Input label={t('apt.set.capacity')} inputMode="numeric" value={String(draft.capacity_per_slot ?? 1)} onChange={(e) => setDraft({ ...draft, capacity_per_slot: Number(e.target.value.replace(/\D/g, '')) || 1 })} />
                    {draft.kind === 'route' ? (
                        <>
                            <Input label={t('apt.set.dailyCap')} inputMode="numeric" value={draft.daily_capacity ? String(draft.daily_capacity) : ''} onChange={(e) => setDraft({ ...draft, daily_capacity: Number(e.target.value.replace(/\D/g, '')) || null })} />
                            <MoneyInput label={t('apt.field.charge')} value={draft.zone_charge ? String(draft.zone_charge) : ''} onChange={(v) => setDraft({ ...draft, zone_charge: v })} />
                            <Select label={t('apt.set.phleb')} value={draft.user_id ?? ''} onChange={(e) => setDraft({ ...draft, user_id: e.target.value })} options={[{ value: '', label: '-' }, ...phlebotomists.map((u) => ({ value: u.id, label: u.name }))]} />
                            <Textarea label={t('apt.set.areas')} value={draft.zone_areas ?? ''} onChange={(e) => setDraft({ ...draft, zone_areas: e.target.value })} rows={2} className="sm:col-span-2" />
                        </>
                    ) : null}
                    <div className="flex items-end gap-3 sm:col-span-2 lg:col-span-3">
                        {err ? <p role="alert" className="me-auto text-[13px] text-danger">{err}</p> : <span className="me-auto" />}
                        <Toggle label={t('apt.set.active')} checked={draft.is_active ?? true} onChange={(v) => setDraft({ ...draft, is_active: v })} />
                        <Button onClick={() => setDraft(null)}>{t('common.cancel')}</Button>
                        <Button variant="primary" loading={busy} onClick={() => void save()} disabled={!draft.name || !draft.code} data-testid="resource-save">{t('common.save')}</Button>
                    </div>
                </div>
            ) : null}
            {resources.length === 0 ? <p className="px-6 pb-6 text-[14px] text-ink-3">{t('apt.set.noResources')}</p> : (
                <ul className="divide-y divide-line px-6 pb-3" data-testid="resource-list">
                    {resources.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center gap-3 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-[15px] font-medium text-ink">{r.name} <span className="ltr-iso text-xs text-ink-3">{r.code}</span></p>
                                <p className="text-[13px] text-ink-2">{t(`apt.kind.${r.kind}` as 'apt.kind.route')}{r.modality ? ` · ${r.modality}` : ''}{r.kind === 'route' && Number(r.zone_charge) > 0 ? ` · ${r.zone_charge}` : ''}{r.daily_capacity ? ` · ${t('apt.set.perDay', { n: r.daily_capacity })}` : ''}</p>
                            </div>
                            {r.is_active === false ? <Badge>{t('apt.set.inactive')}</Badge> : null}
                            <Button size="sm" onClick={() => { setErr(null); setDraft({ ...r, _id: r.id }); }}>{t('apt.edit')}</Button>
                            <Button size="sm" variant="ghost" aria-label={t('apt.remove')} onClick={() => void remove(r)} icon={<Trash2 className="size-4" aria-hidden />} />
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

function Closed({ blackouts, resources }: Props) {
    const { t } = useI18n();
    const { err, busy, run } = useSave();
    const [from, setFrom] = useState(today());
    const [to, setTo] = useState(today());
    const [reason, setReason] = useState('');
    const [res, setRes] = useState('');
    return (
        <Card>
            <CardHeader title={t('apt.set.closed')} description={t('apt.set.closedDesc')} />
            <div className="flex flex-wrap items-end gap-3 px-6 pb-4">
                <DateField label={t('apt.set.from')} value={from} onChange={(v) => { setFrom(v); if (to < v) setTo(v); }} className="w-44" />
                <DateField label={t('apt.set.to')} value={to} onChange={setTo} min={from} className="w-44" />
                <Input label={t('apt.set.reason')} value={reason} onChange={(e) => setReason(e.target.value)} className="min-w-52 flex-1" />
                <Select label={t('apt.set.scope')} value={res} onChange={(e) => setRes(e.target.value)} options={[{ value: '', label: t('apt.set.scopeBranch') }, ...resources.map((r) => ({ value: r.id, label: r.name }))]} className="w-48" />
                <Button variant="primary" loading={busy} disabled={reason.trim().length < 2} onClick={() => void run(() => api.post(`${base}/blackouts`, { date_from: from, date_to: to, reason: reason.trim(), resource_id: res || null }).then(() => setReason('')))}>{t('apt.set.addClosed')}</Button>
            </div>
            {err ? <p role="alert" className="px-6 pb-3 text-[13px] text-danger">{err}</p> : null}
            {blackouts.length === 0 ? <p className="px-6 pb-6 text-[14px] text-ink-3">{t('apt.set.noClosed')}</p> : (
                <ul className="divide-y divide-line px-6 pb-3">
                    {blackouts.map((b) => (
                        <li key={b.id} className="flex items-center gap-3 py-3 text-[14px]">
                            <span className="flex-1"><b>{dayLabel(b.date_from)}</b>{b.date_to !== b.date_from ? ` - ${dayLabel(b.date_to)}` : ''}<span className="block text-[13px] text-ink-2">{b.reason}</span></span>
                            <Button size="sm" variant="ghost" aria-label={t('apt.remove')} onClick={() => void run(() => api.delete(`${base}/blackouts/${b.id}`))} icon={<Trash2 className="size-4" aria-hidden />} />
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}

function Online({ settings: s }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { err, busy, run } = useSave();
    const [v, setV] = useState(s);
    const patch = (k: Partial<AptSettings>) => setV({ ...v, ...k });
    const num = (k: 'min_notice_minutes' | 'max_advance_days' | 'public_cancel_cutoff_minutes', label: string) => <Input label={label} inputMode="numeric" value={String(v[k])} onChange={(e) => patch({ [k]: Number(e.target.value.replace(/\D/g, '')) || 0 } as Partial<AptSettings>)} className="w-44" />;
    const body = () => ({ public_booking_enabled: v.public_booking_enabled, public_types: v.public_types, min_notice_minutes: v.min_notice_minutes, max_advance_days: Math.max(1, v.max_advance_days), public_cancel_cutoff_minutes: v.public_cancel_cutoff_minutes, send_confirmation: v.send_confirmation, send_reminders: v.send_reminders, channels: v.channels });
    const toggle = <T,>(list: T[], x: T) => (list.includes(x) ? list.filter((i) => i !== x) : [...list, x]);
    return (
        <div className="flex flex-col gap-5">
            <Card>
                <CardHeader title={t('apt.set.public')} description={t('apt.set.publicDesc')} />
                <div className="flex flex-col gap-4 px-6 pb-5">
                    <Toggle label={t('apt.set.publicOn')} checked={v.public_booking_enabled} onChange={(x) => patch({ public_booking_enabled: x })} />
                    {v.public_booking_enabled ? (
                        <>
                            <fieldset className="flex flex-wrap gap-4"><legend className="mb-1 text-[13px] text-ink-2">{t('apt.set.publicTypes')}</legend>
                                {APT_TYPES.filter((x) => x === 'lab_visit' || x === 'home_collection').map((x) => <label key={x} className="flex items-center gap-2 text-[14px]"><input type="checkbox" checked={v.public_types.includes(x)} onChange={() => patch({ public_types: toggle(v.public_types, x) })} />{aptType(x)}</label>)}
                            </fieldset>
                            <div className="flex flex-wrap gap-3">{num('min_notice_minutes', t('apt.set.minNotice'))}{num('max_advance_days', t('apt.set.maxAdvance'))}{num('public_cancel_cutoff_minutes', t('apt.set.cutoff'))}</div>
                            {s.public_url ? (
                                <div className="flex flex-wrap items-center gap-2 rounded-xl bg-surface-2 p-3">
                                    <code className="min-w-0 flex-1 text-[12px] break-all text-ink-2" dir="ltr" data-testid="public-url">{s.public_url}</code>
                                    <Button size="sm" icon={<Copy className="size-4" aria-hidden />} onClick={() => void navigator.clipboard.writeText(s.public_url ?? '').then(() => toast.success(t('apt.set.copied')))}>{t('apt.set.copy')}</Button>
                                    <Button size="sm" icon={<RefreshCw className="size-4" aria-hidden />} onClick={() => void (async () => { const c = await confirm({ title: t('apt.set.rotate'), description: t('apt.set.rotateDesc'), danger: true }); if (c.confirmed) await run(() => api.put(base, { rotate_link: true })); })()}>{t('apt.set.rotate')}</Button>
                                </div>
                            ) : <p className="text-[13px] text-ink-3">{t('apt.set.saveForLink')}</p>}
                        </>
                    ) : null}
                </div>
            </Card>
            <Card>
                <CardHeader title={t('apt.set.messages')} description={t('apt.set.messagesDesc')} />
                <div className="flex flex-col gap-4 px-6 pb-5">
                    <Toggle label={t('apt.set.sendConfirm')} checked={v.send_confirmation} onChange={(x) => patch({ send_confirmation: x })} />
                    <Toggle label={t('apt.set.sendRemind')} checked={v.send_reminders} onChange={(x) => patch({ send_reminders: x })} />
                    <fieldset className="flex flex-wrap gap-4"><legend className="mb-1 text-[13px] text-ink-2">{t('apt.set.channels')}</legend>
                        {(['whatsapp', 'sms', 'email'] as const).map((c) => <label key={c} className="flex items-center gap-2 text-[14px]"><input type="checkbox" checked={v.channels.includes(c)} onChange={() => { const n = toggle(v.channels, c); if (n.length > 0) patch({ channels: n }); }} />{t(`apt.chan.${c}` as 'apt.chan.sms')}</label>)}
                    </fieldset>
                </div>
            </Card>
            <div className="flex items-center justify-end gap-3">
                {err ? <p role="alert" className="me-auto text-[13px] text-danger">{err}</p> : null}
                <Button variant="primary" loading={busy} onClick={() => void run(() => api.put(base, body()))} data-testid="online-save">{t('common.save')}</Button>
            </div>
        </div>
    );
}
