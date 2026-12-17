import { useEffect, useState } from 'react';
import { Info, Plus, X } from 'lucide-react';
import { Badge, Button, Input, Select, useToast } from '@/components/ui';
import { AsyncSelect, type AsyncOption } from '@/components/form';
import { Section } from '@/components/admin/kit';
import { A, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';

export const MODES = ['manual_only', 'auto_import_review', 'auto_import_direct', 'off'] as const;
export type Mode = (typeof MODES)[number];
const KINDS = ['wbc_histogram', 'rbc_histogram', 'plt_histogram', 'scattergram', 'urine_image', 'ecg', 'ultrasound', 'microscope', 'other'];

export interface DeptMode { id: string; code: string; name: string; analyzer_mode: Mode }
export interface Profile { id: string; code: string; name: string; family: string; protocol: string; image_kind: string | null; description: string | null; verify_note: string; is_system: boolean; is_active: boolean; maps_count: number | null }

/** The four-way switch. `value === null` means "use the department default". */
export function ModeSection({ value, inheritedMode, onChange, disabled, effective }: { value: Mode | null; inheritedMode: Mode; onChange: (v: Mode | null) => void; disabled: boolean; effective: Mode }) {
    const { t } = useI18n();
    const options: Array<Mode | null> = [null, ...MODES];
    return (
        <Section title={t('an.mode.title')} hint={t('an.mode.hint')}>
            <div role="radiogroup" aria-label={t('an.mode.title')} className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-5" data-testid="mode-switch">
                {options.map((m) => {
                    const checked = value === m;
                    const label = m === null ? t('an.mode.inherit', { mode: t(`an.mode.${inheritedMode}` as MessageKey) }) : t(`an.mode.${m}` as MessageKey);
                    return (
                        <label key={m ?? 'inherit'} className={cn('flex cursor-pointer flex-col gap-1 rounded-xl border p-3 text-sm transition', checked ? 'border-[var(--accent)] bg-accent-soft' : 'border-line bg-surface hover:bg-hover', disabled && 'cursor-not-allowed opacity-60')}>
                            <span className="flex items-center gap-2 font-semibold text-ink">
                                <input type="radio" name="analyzer_mode" className="size-[18px] accent-[var(--accent)]" checked={checked} disabled={disabled} onChange={() => onChange(m)} data-testid={`mode-${m ?? 'inherit'}`} />
                                {label}
                            </span>
                            {m !== null ? <span className="text-[13px] leading-snug text-ink-2">{t(`an.mode.${m}.d` as MessageKey)}</span> : <span className="text-[13px] leading-snug text-ink-2">{t('an.mode.deptHint')}</span>}
                        </label>
                    );
                })}
            </div>
            <p className="mt-3 text-[13px] text-ink-2" data-testid="mode-effective">{t('an.mode.effective', { mode: t(`an.mode.${effective}` as MessageKey) })}</p>
        </Section>
    );
}

/** TCP listener + drop folder settings of one instrument. */
export function ConnectionSection({ draft, set, errors, disabled, dropFolder, interfaceType }: { draft: Record<string, unknown>; set: (k: string, v: unknown) => void; errors: Record<string, string>; disabled: boolean; dropFolder: string | null; interfaceType: string }) {
    const { t } = useI18n();
    const tcp = interfaceType === 'hl7' || interfaceType === 'astm';
    return (
        <Section title={t('an.conn.listenerTitle')} hint={t('an.conn.listenerHint')}>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                <Input label={t('an.conn.port')} type="number" min={1024} max={65535} value={String(draft.tcp_port ?? '')} disabled={disabled || !tcp} error={errors.tcp_port} hint={tcp ? t('an.conn.portHint') : t('ad.ins.ifaceHint')}
                    onChange={(e) => set('tcp_port', e.target.value === '' ? null : Number(e.target.value))} data-testid="tcp-port" />
                <div className="md:col-span-2">
                    <Input label={t('an.conn.ips')} value={String(draft.tcp_allowed_ips ?? '')} disabled={disabled || !tcp} error={errors.tcp_allowed_ips} hint={t('an.conn.ipsHint')} onChange={(e) => set('tcp_allowed_ips', e.target.value === '' ? null : e.target.value)} data-testid="tcp-ips" />
                </div>
                <Select label={t('an.conn.imageKind')} value={String(draft.image_kind ?? '')} disabled={disabled} onChange={(e) => set('image_kind', e.target.value === '' ? null : e.target.value)}
                    options={[{ value: '', label: t('an.conn.imageKindNone') }, ...KINDS.map((k) => ({ value: k, label: t(`an.kind.${k}` as MessageKey) }))]} />
            </div>
            {dropFolder ? (
                <div className="mt-4 rounded-xl bg-surface-2 p-3 text-[13px]">
                    <p className="font-semibold text-ink">{t('an.conn.dropTitle')}</p>
                    <code className="ltr-iso mt-1 block break-all font-mono text-ink-2" data-testid="drop-folder">{dropFolder}</code>
                    <p className="mt-1 text-ink-2">{t('an.conn.dropHint')}</p>
                </div>
            ) : null}
        </Section>
    );
}

/** Pick a generic family profile and copy its codes into this instrument's own map. */
export function ProfileSection({ instrumentId, profileId, manage, onApplied }: { instrumentId: string; profileId: string | null; manage: boolean; onApplied: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [profiles, setProfiles] = useState<Profile[]>([]);
    const [pick, setPick] = useState<string>('');
    const [busy, setBusy] = useState(false);
    const [missing, setMissing] = useState<string[]>([]);
    useEffect(() => { api.get<Envelope<Profile[]>>(`${A}/instruments/profiles`).then((r) => setProfiles(r.data.filter((p) => p.is_active))).catch(() => undefined); }, []);
    const current = profiles.find((p) => p.id === profileId);
    const chosen = profiles.find((p) => p.id === pick);

    const apply = async () => {
        setBusy(true);
        try {
            const r = await api.post<Envelope<{ mapped: number; kept: number; missing: string[] }>>(`${A}/instruments/${instrumentId}/apply-profile`, { profile_id: pick });
            toast.success(t('an.profile.applied', { n: r.data.mapped, k: r.data.kept }));
            setMissing(r.data.missing);
            onApplied();
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Section title={t('an.profile.title')} hint={t('an.profile.hint')}>
            <div className="flex flex-col gap-3">
                <p className="flex items-start gap-2 rounded-lg bg-warning-soft px-3 py-2 text-[13px] text-ink" data-testid="profile-verify"><Info className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />{t('an.profile.verify')}</p>
                <p className="text-[13px] text-ink-2">{current ? t('an.profile.current', { name: current.name }) : t('an.profile.none')}</p>
                {manage ? (
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="min-w-[260px] flex-1">
                            <Select label={t('an.profile.pick')} value={pick} onChange={(e) => setPick(e.target.value)} data-testid="profile-select"
                                options={[{ value: '', label: '–' }, ...profiles.map((p) => ({ value: p.id, label: `${p.name} (${p.protocol.toUpperCase()})` }))]} />
                        </div>
                        <Button variant="primary" disabled={!pick} loading={busy} onClick={() => void apply()} data-testid="profile-apply">{t('an.profile.apply')}</Button>
                    </div>
                ) : null}
                {chosen?.description ? <p className="text-[13px] text-ink-2">{chosen.description}</p> : null}
                {missing.length > 0 ? <p className="text-[13px] text-ink-2">{t('an.profile.missing', { n: missing.length })}: <span className="ltr-iso font-mono">{missing.join(', ')}</span></p> : null}
            </div>
        </Section>
    );
}

/** Department defaults + "pictures print by default" list: the settings that are not about one instrument. */
export function Defaults({ manage }: { manage: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const [depts, setDepts] = useState<DeptMode[]>([]);
    const [tests, setTests] = useState<Array<{ id: string; code: string; name: string; department: string }>>([]);
    const [add, setAdd] = useState<AsyncOption | null>(null);
    const load = () => {
        api.get<Envelope<DeptMode[]>>(`${A}/instruments/department-modes`).then((r) => setDepts(r.data)).catch(() => undefined);
        api.get<Envelope<Array<{ id: string; code: string; name: string; department: string }>>>(`${A}/instruments/print-defaults`).then((r) => setTests(r.data)).catch(() => undefined);
    };
    useEffect(load, []);

    const saveDept = async (d: DeptMode, v: Mode) => {
        setDepts((x) => x.map((r) => (r.id === d.id ? { ...r, analyzer_mode: v } : r)));
        try { await api.put(`${A}/instruments/department-modes/${d.id}`, { analyzer_mode: v }); toast.success(t('an.mode.saved')); } catch (e) { toast.error(e instanceof HttpError ? e.message : t('common.error')); load(); }
    };
    const setPrint = async (id: string, print: boolean) => {
        try { await api.put(`${A}/instruments/print-defaults/${id}`, { print }); load(); } catch (e) { toast.error(e instanceof HttpError ? e.message : t('common.error')); }
    };
    const loader = async (q: string): Promise<AsyncOption[]> => {
        if (q.trim().length < 2) return [];
        const r = await api.get<Envelope<Array<{ id: string; code: string; name: string; department: string }>>>(`${A}/instruments/print-defaults`, { q });
        return r.data.map((x) => ({ value: x.id, label: x.name, description: `${x.department} · ${x.code}` }));
    };

    return (
        <div className="flex flex-col gap-5">
            <Section title={t('an.mode.deptTitle')} hint={t('an.mode.deptHint')}>
                <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid="dept-modes">
                    {depts.map((d) => (
                        <li key={d.id}>
                            <Select label={t('an.mode.deptLabel', { name: d.name })} value={d.analyzer_mode} disabled={!manage} onChange={(e) => void saveDept(d, e.target.value as Mode)} data-testid={`dept-mode-${d.code}`}
                                options={MODES.map((m) => ({ value: m, label: t(`an.mode.${m}` as MessageKey) }))} />
                        </li>
                    ))}
                </ul>
            </Section>
            <Section title={t('an.printDefaults.title')} hint={t('an.printDefaults.hint')}>
                {tests.length === 0 ? <p className="text-[13px] text-ink-3">{t('an.printDefaults.empty')}</p> : (
                    <ul className="mb-4 flex flex-wrap gap-2" data-testid="print-defaults">
                        {tests.map((x) => (
                            <li key={x.id} className="inline-flex items-center gap-1.5 rounded-full bg-active py-1 ps-3 pe-1.5 text-sm"><Badge tone="neutral">{x.code}</Badge>{x.name}
                                {manage ? <button type="button" onClick={() => void setPrint(x.id, false)} className="rounded-full p-1 hover:bg-hover" aria-label={`${t('ad.remove')}: ${x.name}`}><X className="size-3.5" aria-hidden /></button> : null}
                            </li>
                        ))}
                    </ul>
                )}
                {manage ? (
                    <div className="flex max-w-xl items-end gap-3">
                        <div className="flex-1"><AsyncSelect label={t('an.printDefaults.add')} value={add} onChange={setAdd} loader={loader} minChars={2} /></div>
                        <Button icon={<Plus className="size-4" aria-hidden />} disabled={!add} onClick={() => { if (add) void setPrint(add.value, true).then(() => setAdd(null)); }}>{t('ad.add')}</Button>
                    </div>
                ) : null}
            </Section>
        </div>
    );
}
