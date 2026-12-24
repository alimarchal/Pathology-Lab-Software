import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, SettingRow, SettingsGroup, Switch, controlClass, useToast, SelectBox } from '@/components/ui';
import { FormAlert } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { isUrduFontId, loadUrduFont, setUrduFont } from '@/lib/urduFont';
import { cn } from '@/lib/cn';

interface CatalogItem {
    id: string;
    label: string;
    label_ur: string;
    kind: 'nastaliq' | 'naskh' | 'sans';
    pdf_label: string;
    pdf_same: boolean;
}

interface Props {
    catalog: CatalogItem[];
    sample: string;
    default: string;
    print_fonts: string[];
    print_shaper: boolean;
    company: { font: string; user_override: boolean; enabled: boolean; print_font: string | null; print_spacing: string };
    mine: { choice: string | null; effective: string };
    can_company: boolean;
}

/** Sample of real screen furniture (heading, paragraph, table row, button, badge) in the chosen font, with that font's own line-height set. */
function Preview({ font, sample }: { font: string; sample: string }) {
    const { t } = useI18n();
    useEffect(() => {
        if (isUrduFontId(font)) void loadUrduFont(font);
    }, [font]);
    return (
        <div data-urdu-preview={font} lang="ur" dir="rtl" className="px-4 py-4 sm:px-5" data-testid="urdu-preview">
            <h3 className="text-[18px] font-semibold text-ink">{t('uf.previewHeading')}</h3>
            <p className="mt-1 text-[15px] text-ink" data-testid="urdu-preview-line">{sample}</p>
            <p className="text-[15px] font-bold text-ink">{sample}</p>
            <table className="mt-3 w-full text-start text-[14px]">
                <tbody>
                    <tr className="border-b border-line">
                        <td className="py-1.5 text-ink-2">{t('uf.previewCell')}</td>
                        <td className="py-1.5 text-ink"><bdi dir="ltr" className="ltr-iso">13.5 g/dL</bdi></td>
                        <td className="py-1.5"><Badge tone="success" dot>{t('uf.previewBadge')}</Badge></td>
                    </tr>
                </tbody>
            </table>
            <div className="mt-3 flex gap-2">
                <button type="button" tabIndex={-1} className="inline-flex h-9 items-center rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white">{t('uf.previewButton')}</button>
            </div>
        </div>
    );
}

export default function UrduFontPage({ catalog, sample, default: def, print_fonts, print_shaper, company, mine, can_company }: Props) {
    const { t, locale } = useI18n();
    const toast = useToast();
    const [font, setFont] = useState(company.font);
    const [override, setOverride] = useState(company.user_override);
    const [mineChoice, setMineChoice] = useState<string>(mine.choice ?? '');
    const [shown, setShown] = useState<string>(mine.effective);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const label = (c: CatalogItem) => (locale === 'ur' ? c.label_ur : c.label);
    const byId = (id: string) => catalog.find((c) => c.id === id);
    const dirty = font !== company.font || override !== company.user_override;

    const run = async (fn: () => Promise<unknown>, effective: string) => {
        setBusy(true);
        setError(null);
        try {
            await fn();
            toast.success(t('uf.saved'));
            if (isUrduFontId(effective)) setUrduFont(effective, locale === 'ur'); // switch the screens now, no reload
            router.reload({ only: ['company', 'mine', 'urdu_font'], onSuccess: () => { if (isUrduFontId(effective)) setUrduFont(effective, locale === 'ur'); } });
        } catch (e) {
            setError(e instanceof HttpError ? e.message : String(e));
        } finally {
            setBusy(false);
        }
    };

    return (
        <AppLayout title={t('ad.settings.i.urdu_font')} narrow>
            <div className="flex flex-col gap-6">
                <FormAlert message={error} />

                <SettingsGroup title={t('uf.preview')}><Preview font={shown} sample={sample} /></SettingsGroup>

                {can_company ? (
                    <SettingsGroup>
                        <SettingRow inline label={t('uf.enabled')} help={t(company.enabled ? 'uf.enabledOn' : 'uf.enabledOff')}>
                            <Switch checked={company.enabled} disabled={busy} label={t('uf.enabled')} data-testid="urdu-font-enabled"
                                onChange={(on) => {
                                    const effective = on ? (company.user_override && mine.choice ? mine.choice : company.font) : 'system';
                                    setShown(effective);
                                    void run(() => api.put('/settings/urdu-font', { font: company.font, enabled: on }), effective);
                                }} />
                        </SettingRow>
                    </SettingsGroup>
                ) : null}

                {can_company ? (
                    <SettingsGroup title={t('uf.print')} footer={print_shaper ? undefined : t('uf.printNote')}>
                        <SettingRow label={t('uf.printFont')} help={t('uf.printFontHint')}>
                            <SelectBox aria-label={t('uf.printFont')} className={controlClass} value={company.print_font ?? ''} disabled={busy} data-testid="urdu-print-font"
                                onChange={(e) => { const id = e.target.value; if (id) setShown(id); void run(() => api.put('/settings/urdu-font', { print_font: id || null }), mine.effective); }}>
                                <option value="">{t('uf.printFollow', { font: (print_shaper && print_fonts.includes(company.font) ? byId(company.font)?.label : byId(company.font)?.pdf_label) ?? '' })}</option>
                                {catalog.filter((c) => print_fonts.includes(c.id)).map((c) => <option key={c.id} value={c.id}>{label(c)}</option>)}
                            </SelectBox>
                        </SettingRow>
                        <SettingRow label={t('uf.printSpacing')}>
                            <SelectBox aria-label={t('uf.printSpacing')} className={controlClass} value={company.print_spacing} disabled={busy} data-testid="urdu-print-spacing"
                                onChange={(e) => void run(() => api.put('/settings/urdu-font', { print_spacing: e.target.value }), mine.effective)}>
                                {(['compact', 'normal', 'wide'] as const).map((k) => <option key={k} value={k}>{t(`uf.spacing.${k}` as MessageKey)}</option>)}
                            </SelectBox>
                        </SettingRow>
                    </SettingsGroup>
                ) : null}

                {can_company && company.enabled ? (
                    <SettingsGroup title={t('uf.company')} description={t('uf.companyHint')}>
                        <fieldset className="divide-y divide-line" data-testid="urdu-font-list">
                            <legend className="sr-only">{t('uf.choose')}</legend>
                            {catalog.map((c) => (
                                <label key={c.id} className={cn('flex cursor-pointer items-center gap-3 px-4 py-2.5 transition first-of-type:rounded-t-2xl has-[:focus-visible]:shadow-[var(--ring)] sm:px-5', font === c.id ? 'bg-accent-soft' : 'hover:bg-hover')}>
                                    <input type="radio" name="urdu-font" value={c.id} checked={font === c.id} className="size-4 accent-[var(--accent)]" onChange={() => { setFont(c.id); setShown(c.id); }} data-testid={`urdu-font-${c.id}`} />
                                    <span className="min-w-0 flex-1">
                                        <span className="flex flex-wrap items-center gap-2 text-[14px] font-medium text-ink">
                                            <bdi dir="ltr" className="ltr-iso">{c.label}</bdi>
                                            {c.id === def ? <Badge tone="accent">{t('uf.default')}</Badge> : null}
                                        </span>
                                        <span className={cn('block text-[12px]', font === c.id ? 'text-ink-2' : 'text-ink-3')}>{t(`uf.kind.${c.kind}` as MessageKey)}{c.pdf_same || (print_shaper && print_fonts.includes(c.id)) ? '' : ` · ${t('uf.pdfSub', { font: c.pdf_label })}`}</span>
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                        <SettingRow inline label={t('uf.override')} help={t('uf.overrideHint')}><Switch checked={override} onChange={setOverride} label={t('uf.override')} /></SettingRow>
                        <div className="flex flex-wrap justify-end gap-2 px-4 py-3 sm:px-5">
                            <Button disabled={busy || (company.font === def && font === def)} onClick={() => { setFont(def); setShown(def); void run(() => api.put('/settings/urdu-font', { font: null, user_override: override }), mine.choice ?? def); }} data-testid="urdu-font-reset">{t('uf.reset')}</Button>
                            <Button variant="primary" disabled={busy || !dirty} onClick={() => void run(() => api.put('/settings/urdu-font', { font, user_override: override }), mine.choice ?? font)} data-testid="urdu-font-save">{t('uf.save')}</Button>
                        </div>
                    </SettingsGroup>
                ) : can_company ? null : (
                    <SettingsGroup><SettingRow label={t('uf.company')}><p className="text-[14px] text-ink-2 sm:text-end" data-testid="urdu-font-company-readonly"><bdi dir="ltr" className="ltr-iso">{company.enabled ? byId(company.font)?.label : t('uf.system')}</bdi></p></SettingRow></SettingsGroup>
                )}

                <SettingsGroup title={t('uf.mine')}>
                    {company.enabled && company.user_override ? (
                        <>
                            <SettingRow label={t('uf.mine.label')} help={t('uf.mineHint')}>
                                <SelectBox aria-label={t('uf.mine.label')} className={controlClass} value={mineChoice} onChange={(e) => { setMineChoice(e.target.value); setShown(e.target.value || company.font); }} data-testid="urdu-font-mine">
                                    <option value="">{t('uf.followLab')}</option>
                                    {catalog.map((c) => <option key={c.id} value={c.id}>{label(c)}</option>)}
                                </SelectBox>
                            </SettingRow>
                            {mineChoice !== (mine.choice ?? '') ? (
                                <div className="flex justify-end px-4 py-3 sm:px-5">
                                    <Button disabled={busy} onClick={() => void run(() => api.put('/settings/urdu-font/me', { font: mineChoice === '' ? null : mineChoice }), mineChoice === '' ? company.font : mineChoice)} data-testid="urdu-font-mine-save">{t('uf.save')}</Button>
                                </div>
                            ) : null}
                        </>
                    ) : (
                        <p className="px-4 py-3 text-[14px] text-ink-2 sm:px-5" data-testid="urdu-font-no-override">{t(company.enabled ? 'uf.noOverride' : 'uf.systemUsed')}</p>
                    )}
                </SettingsGroup>
            </div>
        </AppLayout>
    );
}
