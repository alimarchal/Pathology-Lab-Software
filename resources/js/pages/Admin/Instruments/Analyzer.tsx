import { useEffect, useState, type ReactNode } from 'react';
import { Info, Plus, X } from 'lucide-react';
import { Button, Input, Select, SettingsGroup, useToast } from '@/components/ui';
import { AsyncSelect, type AsyncOption } from '@/components/form';
import { RowSelect, Section } from '@/components/admin/kit';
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
        <SettingsGroup title={t('an.mode.title')} description={<span data-testid="mode-effective">{t('an.mode.effective', { mode: t(`an.mode.${effective}` as MessageKey) })}</span>}>
            <div role="radiogroup" aria-label={t('an.mode.title')} className="divide-y divide-line" data-testid="mode-switch">
                {options.map((m) => (
                    <label key={m ?? 'inherit'} className={cn('flex cursor-pointer items-start gap-3 px-4 py-2.5 transition first:rounded-t-2xl last:rounded-b-2xl hover:bg-hover sm:px-5', disabled && 'cursor-not-allowed opacity-60')}>
                        <input type="radio" name="analyzer_mode" className="mt-0.5 size-[18px] shrink-0 accent-[var(--accent)]" checked={value === m} disabled={disabled} onChange={() => onChange(m)} data-testid={`mode-${m ?? 'inherit'}`} />
                        <span className="min-w-0">
                            <span className="block text-[14px] font-medium text-ink">{m === null ? t('an.mode.inherit', { mode: t(`an.mode.${inheritedMode}` as MessageKey) }) : t(`an.mode.${m}` as MessageKey)}</span>
                            {m !== null ? <span className="block text-[12.5px] text-ink-3">{t(`an.mode.${m}.d` as MessageKey)}</span> : null}
                        </span>
                    </label>
                ))}
            </div>
        </SettingsGroup>
    );
}

/** TCP listener + drop folder settings of one instrument. */
export function ConnectionSection({ draft, set, errors, disabled, dropFolder, interfaceType, lead }: { lead?: ReactNode; draft: Record<string, unknown>; set: (k: string, v: unknown) => void; errors: Record<string, string>; disabled: boolean; dropFolder: string | null; interfaceType: string }) {
    const { t } = useI18n();
    const tcp = interfaceType === 'hl7' || interfaceType === 'astm';
    return (
        <Section title={t('an.conn.listenerTitle')} hint={t('an.conn.listenerHint')}>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                {lead}
                <Input label={t('an.conn.port')} type="number" min={1024} max={65535} value={String(draft.tcp_port ?? '')} disabled={disabled || !tcp} error={errors.tcp_port} hint={tcp ? t('an.conn.portHint') : undefined}
                    onChange={(e) => set('tcp_port', e.target.value === '' ? null : Number(e.target.value))} data-testid="tcp-port" />
                <div>
                    <Input label={t('an.conn.ips')} value={String(draft.tcp_allowed_ips ?? '')} disabled={disabled || !tcp} error={errors.tcp_allowed_ips} hint={t('an.conn.ipsHint')} onChange={(e) => set('tcp_allowed_ips', e.target.value === '' ? null : e.target.value)} data-testid="tcp-ips" />
                </div>
                <Select label={t('an.conn.imageKind')} value={String(draft.image_kind ?? '')} disabled={disabled} onChange={(e) => set('image_kind', e.target.value === '' ? null : e.target.value)}
                    options={[{ value: '', label: t('an.conn.imageKindNone') }, ...KINDS.map((k) => ({ value: k, label: t(`an.kind.${k}` as MessageKey) }))]} />
            </div>
            {dropFolder ? (
                <div className="mt-4 border-t border-line pt-3 text-[13px]">
                    <p className="font-medium text-ink">{t('an.conn.dropTitle')}</p>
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
                <p className="flex items-start gap-2 text-[13px] text-ink-2" data-testid="profile-verify"><Info className="mt-0.5 size-4 shrink-0 text-warning" aria-hidden />{t('an.profile.verify')}</p>
                <p className="text-[13px] text-ink-2">{current ? t('an.profile.current', { name: current.name }) : t('an.profile.none')}</p>
                {manage ? (
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="min-w-[260px] flex-1">
                            <Select label={t('an.profile.pick')} value={pick} onChange={(e) => setPick(e.target.value)} data-testid="profile-select"
                                options={[{ value: '', label: '–' }, ...profiles.map((p) => ({ value: p.id, label: `${p.name} (${p.protocol.toUpperCase()})` }))]} />
                        </div>
                        <Button className="h-10" disabled={!pick} loading={busy} onClick={() => void apply()} data-testid="profile-apply">{t('an.profile.apply')}</Button>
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
        <div className="flex max-w-4xl flex-col gap-5">
            <SettingsGroup title={t('an.mode.deptTitle')} description={t('an.mode.deptHint')}>
                <div className="divide-y divide-line" data-testid="dept-modes">
                    {depts.map((d) => (
                        <RowSelect key={d.id} label={d.name} value={d.analyzer_mode} disabled={!manage} onChange={(v) => void saveDept(d, v as Mode)} data-testid={`dept-mode-${d.code}`} options={MODES.map((m) => ({ value: m, label: t(`an.mode.${m}` as MessageKey) }))} />
                    ))}
                </div>
            </SettingsGroup>
            <Section title={t('an.printDefaults.title')} hint={t('an.printDefaults.hint')}>
                {tests.length === 0 ? <p className="text-[13px] text-ink-3">{t('an.printDefaults.empty')}</p> : (
                    <ul className="mb-4 flex flex-wrap gap-2" data-testid="print-defaults">
                        {tests.map((x) => (
                            <li key={x.id} className="inline-flex items-center gap-1.5 rounded-full bg-active py-1 ps-3 pe-1.5 text-sm">{x.name}
                                {manage ? <button type="button" onClick={() => void setPrint(x.id, false)} className="rounded-full p-1 hover:bg-hover" aria-label={`${t('ad.remove')}: ${x.name}`}><X className="size-3.5" aria-hidden /></button> : null}
                            </li>
                        ))}
                    </ul>
                )}
                {manage ? (
                    <div className="flex max-w-xl items-end gap-3">
                        <div className="flex-1"><AsyncSelect label={t('an.printDefaults.add')} value={add} onChange={setAdd} loader={loader} minChars={2} /></div>
                        <Button className="h-10" icon={<Plus className="size-4" aria-hidden />} disabled={!add} onClick={() => { if (add) void setPrint(add.value, true).then(() => setAdd(null)); }}>{t('ad.add')}</Button>
                    </div>
                ) : null}
            </Section>
        </div>
    );
}
