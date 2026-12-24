import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { ImagePlus, Paintbrush, Plus, Trash2 } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { FormAlert } from '@/components/form';
import { PrintColourSetting } from '@/components/admin/PrintColourSetting';
import { SignaturePad } from '@/components/admin/SignaturePad';
import { Badge, Button, Input, Select, SettingRow, SettingsGroup, Sheet, Skeleton, Tabs, Textarea, EmptyState, controlClass, useToast, SelectBox } from '@/components/ui';
import { Disclosure, RowInput, RowSelect, RowSwitch, RowTextarea, StickyBar, ToggleRow, useUnsavedGuard, useUrlTab } from '@/components/admin/kit';
import { api, HttpError, httpBlob } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';

interface Profile {
    id: string; branch_id: string | null; name: string; header_mode: 'image' | 'text' | 'none'; footer_mode: 'image' | 'text' | 'none'; letterhead_mode: 'full' | 'compact' | 'blank_preprinted'; layout_preset: Preset; design: string;
    margin_top_mm: number; margin_bottom_mm: number; accent_color: string; font_family: string; urdu_font: string | null; base_font_size: number; signature_layout: 'left' | 'center' | 'right' | 'split';
    watermark_text: string | null; watermark_opacity: number | string; footer_cta_text: string | null; disclaimer: string | null; show_qr: boolean; show_barcode: boolean; show_page_numbers: boolean; is_active: boolean;
    has_logo: boolean; has_header_image: boolean; has_footer_image: boolean; has_watermark_logo: boolean;
    header_blocks?: Blocks | null; footer_blocks?: Blocks | null;
}
type Blocks = { style?: string; name?: string; tagline?: string; accreditation?: string; branch_line?: string; left?: string[]; center?: string[]; right?: string[] };
interface Sig { id: string; user_id: string; display_name: string; qualification: string | null; designation: string | null; registration_body: string | null; registration_no: string | null; is_active: boolean; has_image: boolean; auto_sign_enabled: boolean; signature_source: 'upload' | 'drawn' | null; consent_at: string | null; is_owner: boolean }
type Preset = 'classic' | 'modern' | 'compact';
type AssetKind = 'logo' | 'header_image' | 'footer_image' | 'watermark_logo';

const KINDS = ['cbc', 'lft', 'lipid', 'urine', 'stool', 'culture', 'ultrasound', 'xray', 'ecg', 'histopathology', 'semen', 'long'];
const PRESETS: Preset[] = ['classic', 'modern', 'compact'];
const URDU_FONTS = ['nastaliq', 'gulzar', 'naskh', 'notosans', 'amiri', 'lateef', 'scheherazade', 'harmattan', 'vazirmatn'];
const FONTS = ['sans', 'serif', 'mono', 'urdu_nastaliq', 'urdu_naskh'];
const lines = (v?: string[]) => (v ?? []).join('\n');
const toLines = (v: string) => v.split('\n').map((s) => s.trim()).filter(Boolean).slice(0, 4);

/** ReportDesigns::ALL (the pictures are drawn by `php artisan lab:reports:designs` with an invented lab). */
const DESIGNS = ['standard', 'centered', 'corporate', 'elegant', 'split', 'boxed', 'hospital', 'slim'] as const;

const PARTS = ['templates', 'header', 'footer', 'colours', 'signatures', 'paper'] as const;
type Part = (typeof PARTS)[number];

/** Settings at the start (one group per tab, kept in the address as `?tab=`), the sample report always beside them. */
export default function Designer() {
    const { t } = useI18n();
    const { can } = usePermission();
    // a signer without letterhead rights (a pathologist) sees only the signatures, where he sets up his own digital signature
    const design = can('branding.view');
    const [chosen, setTab] = useUrlTab<Part>(PARTS, 'templates');
    const tab: Part = design ? chosen : 'signatures';
    const label: Record<Part, string> = { templates: t('ad.br.templates'), header: t('ad.br.header'), footer: t('ad.br.footer'), colours: t('mc.br.colours'), signatures: t('ad.br.tabSignatures'), paper: t('mc.br.paper') };
    return (
        <SettingsLayout wide title={t('ad.settings.i.branding')}>
            {design ? (
                <>
                    <div className="no-print mb-4"><Tabs items={PARTS.map((k) => ({ key: k, label: label[k] }))} value={tab} onChange={setTab} /></div>
                    <ProfileDesigner part={tab} canManage={can('branding.manage')} />
                </>
            ) : <div className="max-w-3xl"><Signatures canManage={can('signatures.manage')} /></div>}
        </SettingsLayout>
    );
}

/** Live miniature of a layout preset, drawn with the profile's current accent colour (updates as the colour changes). Decorative: the radio label carries the name. */
function PresetThumb({ preset, accent }: { preset: Preset; accent: string }) {
    const rows = preset === 'compact' ? 13 : 9;
    const gap = preset === 'compact' ? 6.2 : 9;
    return (
        <svg viewBox="0 0 120 150" className="h-auto w-full rounded-md bg-white ring-1 ring-black/10" aria-hidden focusable="false">
            <rect x="8" y="8" width="16" height="10" rx="2" fill={accent} />
            <rect x="28" y="9" width="46" height="4" rx="1" fill={accent} />
            <rect x="28" y="15" width="30" height="2" rx="1" fill="#9aa0a6" />
            <rect x="94" y="7" width="18" height="18" fill="#222" opacity="0.85" />
            {preset === 'classic' ? <><rect x="8" y="26" width="104" height="2" fill={accent} /><rect x="8" y="29" width="104" height="1" fill={accent} opacity="0.5" /></> : null}
            {preset === 'modern' ? <rect x="8" y="27" width="104" height="1.5" fill={accent} /> : null}
            {preset === 'compact' ? <rect x="8" y="27" width="104" height="0.6" fill={accent} /> : null}
            {preset === 'modern' ? <rect x="8" y="33" width="104" height="18" rx="4" fill={accent} opacity="0.14" /> : <rect x="8" y="33" width="104" height="14" fill="none" stroke="#9aa0a6" strokeWidth="0.6" />}
            <rect x="12" y="38" width="30" height="3" rx="1" fill="#333" />
            <rect x="12" y="43" width="20" height="2" rx="1" fill="#9aa0a6" />
            {preset === 'modern' ? <rect x="8" y="58" width="104" height="5" fill={accent} opacity="0.18" /> : <rect x="8" y="58" width="104" height="0.8" fill="#333" />}
            {Array.from({ length: rows }, (_, i) => {
                const y = 66 + i * gap;
                return (
                    <g key={i}>
                        {preset === 'modern' && i % 3 === 0 ? <rect x="8" y={y - 3} width="104" height="5.5" fill={accent} opacity="0.1" /> : null}
                        <rect x="10" y={y - 1} width={30 + ((i * 7) % 18)} height="2" rx="1" fill="#555" />
                        <rect x="60" y={y - 1} width="10" height="2" rx="1" fill={i % 4 === 1 ? '#c0262d' : '#333'} />
                        <rect x="84" y={y - 1} width="18" height="2" rx="1" fill="#9aa0a6" />
                    </g>
                );
            })}
            <rect x="8" y="138" width="104" height="5" fill={preset === 'modern' ? 'none' : accent} opacity={preset === 'compact' ? 0.3 : 1} />
        </svg>
    );
}

function LetterheadThumb({ mode, accent }: { mode: 'full' | 'compact' | 'blank_preprinted'; accent: string }) {
    const blank = mode === 'blank_preprinted';
    return (
        <svg viewBox="0 0 120 80" className="h-auto w-full rounded-md bg-white ring-1 ring-black/10" aria-hidden focusable="false">
            {blank ? <><rect x="6" y="5" width="108" height="14" rx="2" fill="none" stroke="#9aa0a6" strokeDasharray="3 2" strokeWidth="0.8" /><rect x="6" y="66" width="108" height="9" rx="2" fill="none" stroke="#9aa0a6" strokeDasharray="3 2" strokeWidth="0.8" /></>
                : mode === 'full' ? <><rect x="6" y="5" width="14" height="10" rx="2" fill={accent} /><rect x="24" y="6" width="40" height="4" rx="1" fill={accent} /><rect x="24" y="12" width="26" height="2" rx="1" fill="#9aa0a6" /><rect x="6" y="19" width="108" height="1.5" fill={accent} /><rect x="6" y="67" width="108" height="8" fill={accent} opacity="0.85" /></>
                : <><rect x="6" y="5" width="10" height="6" rx="1.5" fill={accent} /><rect x="20" y="6" width="34" height="3" rx="1" fill={accent} /><rect x="6" y="13" width="108" height="0.8" fill={accent} /><rect x="6" y="72" width="108" height="3" fill={accent} opacity="0.5" /></>}
            {[0, 1, 2, 3, 4, 5].map((i) => <rect key={i} x="10" y={(mode === 'compact' ? 20 : 26) + i * 6.5} width={50 + ((i * 11) % 30)} height="2" rx="1" fill="#555" opacity={blank ? 0.6 : 1} />)}
        </svg>
    );
}

function ProfileDesigner({ part, canManage }: { part: Part; canManage: boolean }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const [profiles, setProfiles] = useState<Profile[] | null>(null);
    const [id, setId] = useState<string | null>(null);
    const [draft, setDraft] = useState<Profile | null>(null);
    const [saved, setSaved] = useState<string>('');
    const [err, setErr] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [kind, setKind] = useState('cbc');
    const [prelim, setPrelim] = useState(false);
    const [history, setHistory] = useState(false);
    const [stamp, setStamp] = useState(() => Date.now());

    const loadList = useCallback(async (select?: string) => {
        const r = await api.get<{ data: Profile[] }>('/branding/profiles');
        setProfiles(r.data);
        setId((cur) => select ?? cur ?? r.data.find((p) => p.branch_id === null)?.id ?? r.data[0]?.id ?? null);
    }, []);
    useEffect(() => { void loadList().catch(() => setErr(t('common.error'))); }, [loadList, t]);
    useEffect(() => {
        if (!id) return;
        let live = true;
        api.get<{ data: Profile }>(`/branding/profiles/${id}`).then((r) => { if (live) { setDraft(r.data); setSaved(JSON.stringify(r.data)); setErrors({}); } }).catch(() => setErr(t('common.error')));
        return () => { live = false; };
    }, [id, t]);

    const dirty = draft !== null && JSON.stringify(draft) !== saved;
    useUnsavedGuard(dirty);
    const set = <K extends keyof Profile>(k: K, v: Profile[K]) => setDraft((d) => (d ? { ...d, [k]: v } : d));
    const setBlock = (which: 'header_blocks' | 'footer_blocks', k: keyof Blocks, v: string | string[]) => setDraft((d) => (d ? { ...d, [which]: { ...(d[which] ?? {}), [k]: v } } : d));

    const save = async () => {
        if (!draft) return;
        setBusy(true); setErr(null); setErrors({});
        const { id: _i, branch_id: _b, has_logo, has_header_image, has_footer_image, has_watermark_logo, ...body } = draft;
        void has_logo; void has_header_image; void has_footer_image; void has_watermark_logo;
        try {
            const r = await api.patch<{ data: Profile }>(`/branding/profiles/${draft.id}`, { ...body, watermark_opacity: Number(body.watermark_opacity) });
            const merged = { ...draft, ...r.data };
            setDraft(merged); setSaved(JSON.stringify(merged)); setStamp(Date.now());
            toast.success(t('ad.saved'));
            void loadList();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422 && Object.keys(e.errors).length) {
                setErrors(e.firstErrors);
                setErr(Object.values(e.firstErrors)[0] ?? t('ad.fixErrors')); // the field may sit under another tab
            } else setErr(e instanceof Error ? e.message : t('common.error'));
        } finally { setBusy(false); }
    };
    const create = async () => {
        try { const r = await api.post<{ data: Profile }>('/branding/profiles', { name: t('ad.br.defaultName'), branch_id: null }); await loadList(r.data.id); } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); }
    };
    const upload = async (k: AssetKind, file: File) => {
        if (!draft) return;
        const fd = new FormData(); fd.append('kind', k); fd.append('file', file);
        try { const r = await api.post<{ data: Profile }>(`/branding/profiles/${draft.id}/assets`, fd); setDraft((d) => (d ? { ...d, has_logo: r.data.has_logo, has_header_image: r.data.has_header_image, has_footer_image: r.data.has_footer_image, has_watermark_logo: r.data.has_watermark_logo } : d)); setSaved((s) => { const o = JSON.parse(s) as Profile; return JSON.stringify({ ...o, has_logo: r.data.has_logo, has_header_image: r.data.has_header_image, has_footer_image: r.data.has_footer_image, has_watermark_logo: r.data.has_watermark_logo }); }); setStamp(Date.now()); toast.success(t('ad.br.uploaded')); } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); }
    };
    const removeAsset = async (k: AssetKind) => {
        if (!draft) return;
        try { await api.delete(`/branding/profiles/${draft.id}/assets/${k}`); const r = await api.get<{ data: Profile }>(`/branding/profiles/${draft.id}`); setDraft(r.data); setSaved(JSON.stringify(r.data)); setStamp(Date.now()); } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); }
    };

    if (!profiles) return <Skeleton className="h-64 w-full" />;
    if (profiles.length === 0) return part === 'signatures' ? <div className="max-w-3xl"><Signatures canManage={can('signatures.manage')} /></div> : <EmptyState icon={Paintbrush} title={t('ad.br.emptyTitle')} description={t('ad.br.emptyHint')} action={canManage ? <Button variant="primary" onClick={() => void create()}>{t('ad.br.create')}</Button> : undefined} />;
    const p = draft;
    const dis = !canManage;
    const accent = p && /^#[0-9A-Fa-f]{6}$/.test(p.accent_color) ? p.accent_color : '#0B5FA5';
    const modes = (['text', 'image', 'none'] as const).map((m) => ({ value: m, label: t(`ad.br.mode.${m}` as MessageKey) }));
    const previewSrc = id ? `/branding/profiles/${id}/preview?kind=${kind}${prelim ? '&watermark=PRELIMINARY' : ''}${history ? '&history=1' : ''}${draft ? `&preset=${draft.layout_preset}&design=${draft.design}` : ''}&_=${stamp}#toolbar=0&navpanes=0` : null;

    return (
        <div className="grid grid-cols-1 gap-5 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
            <div className="flex min-w-0 flex-col gap-5">
                <FormAlert message={err} />
                {profiles.length > 1 ? (
                    <SettingsGroup>
                        <RowSelect label={t('ad.br.profile')} value={id ?? ''} onChange={setId} options={profiles.map((x) => ({ value: x.id, label: `${x.name}${x.branch_id ? '' : ` (${t('ad.br.companyDefault')})`}` }))} />
                    </SettingsGroup>
                ) : null}
                {!p ? <Skeleton className="h-64 w-full" /> : null}

                {p && part === 'templates' ? (
                    <SettingsGroup title={t('ad.br.templates')} description={t('ad.br.templatesHint')} footer={p.header_mode !== 'text' || p.letterhead_mode === 'blank_preprinted' ? t('ad.br.templatesText') : undefined}>
                        <fieldset className="grid grid-cols-2 gap-3 p-3 sm:grid-cols-3 sm:p-4 2xl:grid-cols-4" data-testid="report-designs">
                            <legend className="sr-only">{t('ad.br.templates')}</legend>
                            {DESIGNS.map((d) => (
                                <Choice key={d} name="design" label={t(`ad.br.design.${d}` as MessageKey)} checked={(p.design ?? 'standard') === d} disabled={dis} onChange={() => set('design', d)}>
                                    <img src={`/images/report-designs/${d}.png`} alt="" loading="lazy" width={420} height={594} className="aspect-[210/297] w-full rounded-md border border-line bg-white object-cover object-top" />
                                </Choice>
                            ))}
                        </fieldset>
                    </SettingsGroup>
                ) : null}

                {p && part === 'header' ? (
                    <SettingsGroup title={t('ad.br.header')}>
                        <RowSelect label={t('ad.br.headerMode')} value={p.header_mode} disabled={dis} onChange={(v) => set('header_mode', v as Profile['header_mode'])} error={errors.header_mode} options={modes} />
                        {p.header_mode === 'text' ? (
                            <>
                                <RowSelect label={t('ad.br.headerStyle')} value={p.header_blocks?.style ?? 'classic'} disabled={dis} onChange={(v) => setBlock('header_blocks', 'style', v)} options={['classic', 'band', 'centered', 'plain'].map((m) => ({ value: m, label: t(`ad.br.hstyle.${m}` as MessageKey) }))} />
                                <RowInput label={t('ad.br.labName')} help={t('ad.br.labNameHint')} value={p.header_blocks?.name ?? ''} disabled={dis} onChange={(v) => setBlock('header_blocks', 'name', v)} />
                                <RowInput label={t('ad.br.tagline')} value={p.header_blocks?.tagline ?? ''} disabled={dis} onChange={(v) => setBlock('header_blocks', 'tagline', v)} />
                            </>
                        ) : null}
                        <Asset label={t('ad.br.logo')} has={p.has_logo} disabled={dis} onPick={(f) => void upload('logo', f)} onRemove={() => void removeAsset('logo')} />
                        {p.header_mode === 'image' || p.has_header_image ? <Asset label={t('ad.br.headerImage')} has={p.has_header_image} disabled={dis} onPick={(f) => void upload('header_image', f)} onRemove={() => void removeAsset('header_image')} hint={t('ad.br.headerImageHint')} /> : null}
                        {p.header_mode === 'text' ? (
                            <Disclosure label={t('ad.br.moreLines')} className="px-4 py-3 sm:px-5">
                                <div className="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-3">
                                    {(['left', 'center', 'right'] as const).map((k) => <Textarea key={k} label={t(`ad.br.line.${k}` as MessageKey)} rows={3} disabled={dis} value={lines(p.header_blocks?.[k])} onChange={(e) => setBlock('header_blocks', k, toLines(e.target.value))} />)}
                                </div>
                            </Disclosure>
                        ) : null}
                    </SettingsGroup>
                ) : null}

                {p && part === 'footer' ? (
                    <SettingsGroup title={t('ad.br.footer')}>
                        <RowSelect label={t('ad.br.footerMode')} value={p.footer_mode} disabled={dis} onChange={(v) => set('footer_mode', v as Profile['footer_mode'])} error={errors.footer_mode} options={modes} />
                        {p.footer_mode === 'text' ? <RowSelect label={t('ad.br.footerStyle')} value={p.footer_blocks?.style ?? 'classic'} disabled={dis} onChange={(v) => setBlock('footer_blocks', 'style', v)} options={['classic', 'band', 'plain'].map((m) => ({ value: m, label: t(`ad.br.fstyle.${m}` as MessageKey) }))} /> : null}
                        {p.footer_mode === 'image' || p.has_footer_image ? <Asset label={t('ad.br.footerImage')} has={p.has_footer_image} disabled={dis} onPick={(f) => void upload('footer_image', f)} onRemove={() => void removeAsset('footer_image')} /> : null}
                        <RowInput label={t('ad.br.cta')} help={t('ad.br.ctaHint')} stacked value={p.footer_cta_text ?? ''} disabled={dis} onChange={(v) => set('footer_cta_text', v)} error={errors.footer_cta_text} />
                        <RowInput label={t('ad.br.accreditation')} value={p.footer_blocks?.accreditation ?? ''} disabled={dis} onChange={(v) => setBlock('footer_blocks', 'accreditation', v)} />
                        <RowInput label={t('ad.br.branchLine')} value={p.footer_blocks?.branch_line ?? ''} disabled={dis} onChange={(v) => setBlock('footer_blocks', 'branch_line', v)} />
                        <RowTextarea label={t('ad.br.disclaimer')} value={p.disclaimer ?? ''} disabled={dis} onChange={(v) => set('disclaimer', v)} error={errors.disclaimer} />
                        <RowSwitch label={t('ad.br.pageNumbers')} checked={p.show_page_numbers} disabled={dis} onChange={(v) => set('show_page_numbers', v)} />
                    </SettingsGroup>
                ) : null}

                {p && part === 'colours' ? (
                    <>
                        <SettingsGroup title={t('ad.br.look')}>
                            <SettingRow label={t('ad.br.accent')} error={errors.accent_color}>
                                <div className="flex items-center gap-2">
                                    <input type="color" aria-label={t('ad.br.accent')} value={accent} disabled={dis} onChange={(e) => set('accent_color', e.target.value.toUpperCase())} className="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-line bg-surface p-1" />
                                    <input aria-label={t('ad.br.accentHex')} value={p.accent_color} disabled={dis} onChange={(e) => set('accent_color', e.target.value)} dir="ltr" className={cn(controlClass, 'font-mono')} />
                                </div>
                            </SettingRow>
                            <RowSelect label={t('ad.br.font')} value={p.font_family} disabled={dis} onChange={(v) => set('font_family', v)} options={FONTS.map((f) => ({ value: f, label: t(`ad.br.font.${f}` as MessageKey) }))} />
                            <RowInput label={t('ad.br.fontSize')} type="number" min={7} max={14} value={p.base_font_size} disabled={dis} onChange={(v) => set('base_font_size', Number(v))} error={errors.base_font_size} />
                            <RowSelect label={t('uf.report.label')} help={t('uf.report.hint')} value={p.urdu_font ?? ''} disabled={dis} onChange={(v) => set('urdu_font', v === '' ? null : v)} options={[{ value: '', label: t('uf.report.follow') }, ...URDU_FONTS.map((f) => ({ value: f, label: f }))]} />
                        </SettingsGroup>
                        <SettingsGroup title={t('ad.br.watermark')}>
                            <RowInput label={t('ad.br.wmText')} value={p.watermark_text ?? ''} disabled={dis} onChange={(v) => set('watermark_text', v)} error={errors.watermark_text} />
                            <Asset label={t('ad.br.wmLogo')} has={p.has_watermark_logo} disabled={dis} onPick={(f) => void upload('watermark_logo', f)} onRemove={() => void removeAsset('watermark_logo')} />
                            <SettingRow label={`${t('ad.br.wmOpacity')}: ${Math.round(Number(p.watermark_opacity) * 100)}%`}>
                                <input type="range" aria-label={t('ad.br.wmOpacity')} min={0} max={1} step={0.05} value={Number(p.watermark_opacity)} disabled={dis} onChange={(e) => set('watermark_opacity', Number(e.target.value))} className="h-10 w-full accent-[var(--accent)]" />
                            </SettingRow>
                        </SettingsGroup>
                    </>
                ) : null}

                {part === 'signatures' ? (
                    <>
                        {p ? <SettingsGroup><RowSelect label={t('ad.br.sigLayout')} value={p.signature_layout} disabled={dis} onChange={(v) => set('signature_layout', v as Profile['signature_layout'])} options={['left', 'center', 'right', 'split'].map((f) => ({ value: f, label: t(`ad.br.sl.${f}` as MessageKey) }))} /></SettingsGroup> : null}
                        <Signatures canManage={can('signatures.manage')} />
                    </>
                ) : null}

                {p && part === 'paper' ? (
                    <>
                        <SettingsGroup title={t('ad.br.preset')}>
                            <fieldset className="grid grid-cols-3 gap-2 p-3 sm:gap-3 sm:p-4">
                                <legend className="sr-only">{t('ad.br.preset')}</legend>
                                {PRESETS.map((m) => (
                                    <Choice key={m} name="preset" label={t(`ad.br.preset.${m}` as MessageKey)} checked={p.layout_preset === m} disabled={dis} onChange={() => set('layout_preset', m)}><PresetThumb preset={m} accent={accent} /></Choice>
                                ))}
                            </fieldset>
                        </SettingsGroup>
                        <SettingsGroup title={t('ad.br.paper')}>
                            <fieldset className="grid grid-cols-3 gap-2 p-3 sm:gap-3 sm:p-4">
                                <legend className="sr-only">{t('ad.br.letterheadMode')}</legend>
                                {(['full', 'compact', 'blank_preprinted'] as const).map((m) => (
                                    <Choice key={m} name="lhm" label={t(`ad.br.lh.${m}` as MessageKey)} checked={p.letterhead_mode === m} disabled={dis} onChange={() => set('letterhead_mode', m)}><LetterheadThumb mode={m} accent={accent} /></Choice>
                                ))}
                            </fieldset>
                            <RowInput label={t('ad.br.marginTop')} help={p.letterhead_mode === 'blank_preprinted' ? t('ad.br.marginHint') : undefined} type="number" min={10} max={120} value={p.margin_top_mm} disabled={dis} onChange={(v) => set('margin_top_mm', Number(v))} error={errors.margin_top_mm} />
                            <RowInput label={t('ad.br.marginBottom')} type="number" min={10} max={120} value={p.margin_bottom_mm} disabled={dis} onChange={(v) => set('margin_bottom_mm', Number(v))} error={errors.margin_bottom_mm} />
                        </SettingsGroup>
                        <SettingsGroup title={t('ad.br.extras')}>
                            <RowSwitch label={t('ad.br.showQr')} help={t('ad.br.showQrHint')} checked={p.show_qr} disabled={dis} onChange={(v) => set('show_qr', v)} />
                            <RowSwitch label={t('ad.br.showBarcode')} checked={p.show_barcode} disabled={dis} onChange={(v) => set('show_barcode', v)} />
                            <RowSwitch label={t('mc.br.active')} checked={p.is_active} disabled={dis} onChange={(v) => set('is_active', v)} />
                        </SettingsGroup>
                        <PrintColourSetting />
                    </>
                ) : null}
                {canManage && p && dirty ? <StickyBar note={<span role="status">{t('ad.br.unsaved')}</span>}><Button onClick={() => { setDraft(JSON.parse(saved) as Profile); setErrors({}); setErr(null); }}>{t('ad.discard')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="branding-save">{t('ad.save')}</Button></StickyBar> : null}
            </div>

            <aside className="min-w-0 xl:sticky xl:top-20 xl:self-start" aria-label={t('ad.br.preview')}>
                <div className="flex flex-col gap-3 rounded-2xl bg-surface p-4 shadow-sm">
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <h2 className="text-[15px] font-semibold text-ink">{t('ad.br.preview')}</h2>
                        {dirty ? <Badge tone="warning">{t('ad.br.previewStale')}</Badge> : null}
                        <SelectBox aria-label={t('ad.br.sample')} value={kind} onChange={(e) => setKind(e.target.value)} className={cn(controlClass, 'ms-auto !h-9 !w-auto max-w-44')}>{KINDS.map((k) => <option key={k} value={k}>{t(`ad.br.kind.${k}` as MessageKey)}</option>)}</SelectBox>
                    </div>
                    <div className="flex flex-wrap gap-x-5 gap-y-1 text-[13px] text-ink-2">
                        <label className="flex items-center gap-2" title={t('ad.br.historyHint')}><input type="checkbox" checked={history} onChange={(e) => setHistory(e.target.checked)} className="size-4 accent-[var(--accent)]" data-testid="preview-history" />{t('ad.br.history')}</label>
                        <label className="flex items-center gap-2"><input type="checkbox" checked={prelim} onChange={(e) => setPrelim(e.target.checked)} className="size-4 accent-[var(--accent)]" />{t('ad.br.prelim')}</label>
                    </div>
                    {previewSrc ? <iframe key={previewSrc} title={t('ad.br.previewTitle')} src={previewSrc} className="h-[70vh] w-full rounded-xl bg-active" data-testid="branding-preview" /> : null}
                </div>
            </aside>
        </div>
    );
}

/** A picture radio: thumbnail above, radio and name below. */
function Choice({ name, label, checked, disabled, onChange, children }: { name: string; label: string; checked: boolean; disabled: boolean; onChange: () => void; children: ReactNode }) {
    return (
        <label className={cn('flex cursor-pointer flex-col gap-2 rounded-xl p-2 ring-1 transition has-[:focus-visible]:ring-2', checked ? 'bg-accent-soft ring-[var(--accent)]' : 'ring-line hover:bg-hover')}>
            {children}
            <span className="flex items-start gap-2 text-[13px] font-medium text-ink"><input type="radio" name={name} className="mt-0.5 shrink-0 accent-[var(--accent)]" checked={checked} disabled={disabled} onChange={onChange} />{label}</span>
        </label>
    );
}

function Asset({ label, has, onPick, onRemove, disabled, hint, error }: { label: string; has: boolean; onPick: (f: File) => void; onRemove: () => void; disabled?: boolean; hint?: string; error?: string }) {
    const { t } = useI18n();
    const ref = useRef<HTMLInputElement>(null);
    return (
        <SettingRow label={label} help={hint} error={error}>
            <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                <input ref={ref} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" tabIndex={-1} aria-label={label} onChange={(e) => { const f = e.target.files?.[0]; if (f) onPick(f); e.target.value = ''; }} />
                {has ? <><Badge tone="success">{t('ad.br.uploadedBadge')}</Badge>{!disabled ? <Button size="sm" variant="ghost" aria-label={`${t('ad.delete')} ${label}`} icon={<Trash2 className="size-4" aria-hidden />} onClick={onRemove} /> : null}</> : null}
                <Button size="sm" disabled={disabled} aria-label={`${has ? t('ad.br.replace') : t('ad.br.upload')}: ${label}`} icon={<ImagePlus className="size-4" aria-hidden />} onClick={() => ref.current?.click()}>{has ? t('ad.br.replace') : t('ad.br.upload')}</Button>
            </div>
        </SettingRow>
    );
}

function Signatures({ canManage }: { canManage: boolean }) {
    const { t } = useI18n();
    const [rows, setRows] = useState<Sig[] | null>(null);
    const [edit, setEdit] = useState<Sig | 'new' | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const load = useCallback(() => api.get<{ data: Sig[] }>('/branding/signatures').then((r) => setRows(r.data)).catch(() => setErr(t('common.error'))), [t]);
    useEffect(() => { void load(); }, [load]);
    const [labAllows, setLabAllows] = useState<boolean | null>(null);
    useEffect(() => { api.get<{ data: { allowed: boolean } }>('/branding/signatures/settings').then((r) => setLabAllows(r.data.allowed)).catch(() => setLabAllows(null)); }, []);
    const { can: canPerm } = usePermission();
    const canLab = canPerm('branding.manage');
    const toggleLab = async (v: boolean) => { setLabAllows(v); try { await api.put('/branding/signatures/settings', { allowed: v }); } catch { setLabAllows(!v); setErr(t('common.error')); } };
    return (
        <div className="flex flex-col gap-5">
            <FormAlert message={err} />
            <SettingsGroup title={t('ad.br.sigTitle')} actions={canManage ? <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setEdit('new')}>{t('ad.br.sigNew')}</Button> : undefined}>
                {!rows ? <div className="p-4"><Skeleton className="h-16 w-full" /></div> : rows.length === 0 ? <p className="px-5 py-4 text-[13px] text-ink-3">{t('ad.br.sigEmpty')}</p> : rows.map((s) => (
                    <button key={s.id} type="button" className="flex w-full flex-wrap items-center justify-between gap-2 px-4 py-3 text-start transition first:rounded-t-2xl last:rounded-b-2xl hover:bg-hover sm:px-5" onClick={() => setEdit(s)}>
                        <span className="min-w-0"><span className="block text-[14px] font-medium text-ink">{s.display_name}</span><span className="block text-[12.5px] text-ink-3">{[s.qualification, s.designation].filter(Boolean).join(' · ')}{s.registration_no ? ` · ${s.registration_body ?? ''} ${s.registration_no}` : ''}</span></span>
                        <span className="flex gap-2">{s.has_image ? null : <Badge tone="warning">{t('ad.br.sigNoImage')}</Badge>}{s.auto_sign_enabled ? <Badge tone="accent">{t('ad.ds.auto')}</Badge> : null}{s.is_active ? null : <Badge>{t('ad.inactive')}</Badge>}</span>
                    </button>
                ))}
            </SettingsGroup>
            {labAllows !== null ? <SettingsGroup><RowSwitch label={t('ad.ds.labAllow')} help={t('ad.ds.labHint')} checked={labAllows} onChange={(v) => void toggleLab(v)} disabled={!canLab} /></SettingsGroup> : null}
            {edit ? <SigSheet sig={edit} canManage={canManage} existing={rows ?? []} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); void load(); }} /> : null}
        </div>
    );
}

function SigSheet({ sig, canManage, existing, onClose, onSaved }: { sig: Sig | 'new'; canManage: boolean; existing: Sig[]; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const isNew = sig === 'new';
    const [f, setF] = useState({ user_id: isNew ? '' : sig.user_id, display_name: isNew ? '' : sig.display_name, qualification: isNew ? '' : (sig.qualification ?? ''), designation: isNew ? '' : (sig.designation ?? ''), registration_body: isNew ? '' : (sig.registration_body ?? ''), registration_no: isNew ? '' : (sig.registration_no ?? ''), is_active: isNew ? true : sig.is_active });
    const [users, setUsers] = useState<Array<{ id: string; name: string }>>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    useEffect(() => { if (isNew) api.get<{ users: { data: Array<{ id: string; name: string }> } }>('/access/users', { per_page: 100 }).then((r) => setUsers(r.users.data)).catch(() => setUsers([])); }, [isNew]);
    const free = useMemo(() => users.filter((u) => !existing.some((e) => e.user_id === u.id)), [users, existing]);
    const save = async () => {
        setBusy(true); setErr(null); setErrors({});
        const body = { ...f, qualification: f.qualification || null, designation: f.designation || null, registration_body: f.registration_body || null, registration_no: f.registration_no || null };
        try {
            if (isNew) await api.post('/branding/signatures', body); else { const { user_id: _u, ...rest } = body; void _u; await api.patch(`/branding/signatures/${sig.id}`, rest); }
            toast.success(t('ad.saved')); onSaved();
        } catch (e) { if (e instanceof HttpError && e.status === 422 && Object.keys(e.errors).length) setErrors(e.firstErrors); else setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    const set = (k: keyof typeof f, v: string | boolean) => setF((x) => ({ ...x, [k]: v }));
    return (
        <Sheet open onClose={onClose} title={isNew ? t('ad.br.sigNew') : f.display_name} footer={canManage ? <Button variant="primary" loading={busy} onClick={() => void save()}>{t('ad.save')}</Button> : undefined}>
            <div className="flex flex-col gap-4">
                <FormAlert message={err} />
                {isNew ? <Select label={t('ad.br.sigUser')} value={f.user_id} onChange={(e) => { set('user_id', e.target.value); const u = users.find((x) => x.id === e.target.value); if (u && !f.display_name) set('display_name', u.name); }} error={errors.user_id} options={[{ value: '', label: t('ad.choose') }, ...free.map((u) => ({ value: u.id, label: u.name }))]} /> : null}
                <Input label={t('ad.br.sigName')} value={f.display_name} onChange={(e) => set('display_name', e.target.value)} error={errors.display_name} required disabled={!canManage} />
                <Input label={t('ad.br.sigQual')} value={f.qualification} onChange={(e) => set('qualification', e.target.value)} error={errors.qualification} disabled={!canManage} placeholder="MBBS, FCPS (Histopathology)" />
                <Input label={t('ad.br.sigDesig')} value={f.designation} onChange={(e) => set('designation', e.target.value)} disabled={!canManage} placeholder="Consultant Pathologist" />
                <div className="grid grid-cols-2 gap-4">
                    <Input label={t('ad.br.sigBody')} value={f.registration_body} onChange={(e) => set('registration_body', e.target.value)} disabled={!canManage} placeholder="PMDC" />
                    <Input label={t('ad.br.sigRegNo')} value={f.registration_no} onChange={(e) => set('registration_no', e.target.value)} disabled={!canManage} />
                </div>
                <ToggleRow label={t('ad.active')} checked={f.is_active} onChange={(v) => set('is_active', v)} disabled={!canManage} />
                {!isNew ? <DigitalSignaturePanel sig={sig} canManage={canManage} onChanged={onSaved} setErr={setErr} /> : null}
            </div>
        </Sheet>
    );
}

/** Image (upload or draw) + the "apply my digital signature automatically" switch with its consent. Only the signer can switch it on. */
function DigitalSignaturePanel({ sig: initial, canManage, onChanged, setErr }: { sig: Sig; canManage: boolean; onChanged: () => void; setErr: (m: string | null) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [sig, setSig] = useState<Sig>(initial);
    const [mode, setMode] = useState<'upload' | 'draw'>('upload');
    const [preview, setPreview] = useState<string | null>(null);
    const [consent, setConsent] = useState(false);
    const [busy, setBusy] = useState(false);
    const file = useRef<HTMLInputElement>(null);
    const dirty = useRef(false);
    useEffect(() => () => { if (dirty.current) onChanged(); }, []); // eslint-disable-line react-hooks/exhaustive-deps
    const mine = sig.is_owner;
    const mayEdit = mine || canManage;

    useEffect(() => {
        let url: string | null = null;
        let live = true;
        if (sig.has_image) httpBlob('GET', `/branding/signatures/${sig.id}/image`).then((r) => { if (live) { url = URL.createObjectURL(r.blob); setPreview(url); } }).catch(() => setPreview(null));
        else setPreview(null);
        return () => { live = false; if (url) URL.revokeObjectURL(url); };
    }, [sig.id, sig.has_image, sig.signature_source, sig.consent_at, sig.auto_sign_enabled]);

    const run = async (fn: () => Promise<{ data: Sig }>, ok: string) => {
        setBusy(true); setErr(null);
        try { const r = await fn(); setSig(r.data); toast.success(ok); dirty.current = true; } catch (e) { setErr(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(false); }
    };
    const send = (blob: Blob, name: string, source: 'upload' | 'drawn') => { const fd = new FormData(); fd.append('file', blob, name); fd.append('source', source); return run(() => api.post<{ data: Sig }>(`/branding/signatures/${sig.id}/image`, fd), t('ad.br.uploaded')); };
    const toggle = (on: boolean) => run(() => api.patch<{ data: Sig }>(`/branding/signatures/${sig.id}/auto-sign`, { enabled: on, consent: on ? consent : false }), on ? t('ad.ds.on') : t('ad.ds.off'));

    return (
        <div className="flex flex-col gap-4 border-t border-line pt-4">
            <div>
                <p className="text-sm font-semibold text-ink">{t('ad.ds.title')}</p>
                <p className="text-[13px] text-ink-3">{t('ad.ds.hint')}</p>
            </div>
            <div className="flex h-28 items-center justify-center rounded-lg bg-white ring-1 ring-[var(--border)]" aria-label={t('ad.ds.preview')}>
                {preview ? <img src={preview} alt={t('ad.ds.preview')} className="max-h-24 max-w-full object-contain" /> : <span className="text-[13px] text-ink-3">{t('ad.br.sigNoImage')}</span>}
            </div>
            {mayEdit ? (
                <>
                    <div className="flex gap-2" role="group" aria-label={t('ad.br.sigImageLabel')}>
                        {(['upload', 'draw'] as const).map((m) => <Button key={m} size="sm" variant={mode === m ? 'secondary' : 'ghost'} aria-pressed={mode === m} onClick={() => setMode(m)}>{t(m === 'upload' ? 'ad.ds.modeUpload' : 'ad.ds.modeDraw')}</Button>)}
                    </div>
                    {mode === 'upload' ? (
                        <div>
                            <input ref={file} type="file" accept="image/png,image/jpeg" className="sr-only" tabIndex={-1} aria-label={t('ad.br.sigImageLabel')} onChange={(e) => { const x = e.target.files?.[0]; if (x) void send(x, x.name, 'upload'); e.target.value = ''; }} />
                            <Button size="sm" icon={<ImagePlus className="size-4" aria-hidden />} loading={busy} onClick={() => file.current?.click()}>{sig.has_image ? t('ad.br.replace') : t('ad.br.upload')}</Button>
                            <p className="mt-1 text-[13px] text-ink-3">{t('ad.ds.imageHint')}</p>
                        </div>
                    ) : <SignaturePad label={t('ad.ds.canvas')} clearLabel={t('ad.ds.clear')} useLabel={t('ad.ds.useDrawn')} busy={busy} onUse={(b) => void send(b, 'signature.png', 'drawn')} />}
                    {sig.has_image ? <Button size="sm" variant="ghost" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void run(() => api.delete<{ data: Sig }>(`/branding/signatures/${sig.id}/image`), t('ad.ds.removed'))}>{t('ad.ds.remove')}</Button> : null}
                </>
            ) : null}
            <div className="border-t border-[var(--border)] pt-3">
                {sig.auto_sign_enabled ? (
                    <ToggleRow label={t('ad.ds.toggle')} hint={sig.consent_at ? t('ad.ds.consentedAt', { at: new Date(sig.consent_at).toLocaleString() }) : undefined} checked onChange={() => void toggle(false)} disabled={!mayEdit} />
                ) : mine ? (
                    <div className="flex flex-col gap-3">
                        <ToggleRow label={t('ad.ds.toggle')} hint={sig.has_image ? undefined : t('ad.ds.needImage')} checked={false} onChange={() => { if (consent) void toggle(true); }} disabled={!sig.has_image || !consent} />
                        <label className="flex items-start gap-2 text-sm text-ink">
                            <input type="checkbox" className="mt-0.5 size-4 accent-[var(--accent)]" checked={consent} disabled={!sig.has_image} onChange={(e) => setConsent(e.target.checked)} />
                            <span>{t('ad.ds.consent')}</span>
                        </label>
                    </div>
                ) : <p className="text-[13px] text-ink-3">{t('ad.ds.ownerOnly')}</p>}
                <p className="mt-2 text-[13px] text-ink-3">{t('ad.ds.offHint')}</p>
            </div>
        </div>
    );
}
