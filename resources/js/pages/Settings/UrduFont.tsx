import { useEffect } from 'react';
import { router } from '@inertiajs/react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Badge, Button, SettingRow, SettingsGroup, Switch, controlClass, SelectBox } from '@/components/ui';
import { SaveBar, useSettingsForm } from '@/components/settings/form';
import { api } from '@/lib/http';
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

interface Values { enabled: boolean; font: string; user_override: boolean; print_font: string; print_spacing: string; mine: string }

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
    const byId = (id: string) => catalog.find((c) => c.id === id);
    const label = (c: CatalogItem) => (locale === 'ur' ? c.label_ur : c.label);
    const effective = (x: Values) => (!x.enabled ? 'system' : x.user_override && x.mine ? x.mine : x.font);
    const form = useSettingsForm<Values>(
        async ({ mine: own, print_font: paper, ...company_values }, next) => {
            const body = { ...company_values, ...(paper === undefined ? {} : { print_font: paper || null }) };
            if (Object.keys(body).length > 0) await api.put('/settings/urdu-font', body);
            if (own !== undefined && next.enabled && next.user_override) await api.put('/settings/urdu-font/me', { font: own || null });
            // switch the screens now, no reload
            const now = effective(next);
            const apply = () => { if (isUrduFontId(now)) setUrduFont(now, locale === 'ur'); };
            apply();
            router.reload({ only: ['company', 'mine', 'urdu_font'], onSuccess: apply });
        },
        { enabled: company.enabled, font: company.font, user_override: company.user_override, print_font: company.print_font ?? '', print_spacing: company.print_spacing, mine: mine.choice ?? '' },
    );
    const { values: v, set } = form;

    return (
        <SettingsLayout title={t('ad.settings.i.urdu_font')} narrow>
            <div className="flex flex-col gap-6">
                <SettingsGroup title={t('uf.preview')}><Preview font={effective(v)} sample={sample} /></SettingsGroup>

                {can_company ? (
                    <SettingsGroup>
                        <SettingRow id="enabled" inline label={t('uf.enabled')} help={t(v.enabled ? 'uf.enabledOn' : 'uf.enabledOff')}>
                            <Switch checked={v.enabled} label={t('uf.enabled')} data-testid="urdu-font-enabled" onChange={(on) => set('enabled', on)} />
                        </SettingRow>
                        {v.enabled ? <SettingRow inline label={t('uf.override')} help={t('uf.overrideHint')}><Switch checked={v.user_override} onChange={(on) => set('user_override', on)} label={t('uf.override')} /></SettingRow> : null}
                    </SettingsGroup>
                ) : null}

                {can_company && v.enabled ? (
                    <SettingsGroup id="font" title={t('uf.company')} description={t('uf.companyHint')} actions={v.font === def ? undefined : <Button size="sm" onClick={() => set('font', def)} data-testid="urdu-font-reset">{t('uf.reset')}</Button>}>
                        <fieldset className="divide-y divide-line" data-testid="urdu-font-list">
                            <legend className="sr-only">{t('uf.choose')}</legend>
                            {catalog.map((c) => (
                                <label key={c.id} className={cn('flex cursor-pointer items-center gap-3 px-4 py-2.5 transition first-of-type:rounded-t-2xl last-of-type:rounded-b-2xl has-[:focus-visible]:shadow-[var(--ring)] sm:px-5', v.font === c.id ? 'bg-accent-soft' : 'hover:bg-hover')}>
                                    <input type="radio" name="urdu-font" value={c.id} checked={v.font === c.id} className="size-4 accent-[var(--accent)]" onChange={() => set('font', c.id)} data-testid={`urdu-font-${c.id}`} />
                                    <span className="min-w-0 flex-1">
                                        <span className="flex flex-wrap items-center gap-2 text-[14px] font-medium text-ink">
                                            <bdi dir="ltr" className="ltr-iso">{c.label}</bdi>
                                            {c.id === def ? <Badge tone="accent">{t('uf.default')}</Badge> : null}
                                        </span>
                                        <span className={cn('block text-[12px]', v.font === c.id ? 'text-ink-2' : 'text-ink-3')}>{t(`uf.kind.${c.kind}` as MessageKey)}{c.pdf_same || (print_shaper && print_fonts.includes(c.id)) ? '' : ` · ${t('uf.pdfSub', { font: c.pdf_label })}`}</span>
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                    </SettingsGroup>
                ) : can_company ? null : (
                    <SettingsGroup><SettingRow label={t('uf.company')}><p className="text-[14px] text-ink-2 sm:text-end" data-testid="urdu-font-company-readonly"><bdi dir="ltr" className="ltr-iso">{company.enabled ? byId(company.font)?.label : t('uf.system')}</bdi></p></SettingRow></SettingsGroup>
                )}

                {can_company ? (
                    <SettingsGroup title={t('uf.print')} footer={print_shaper ? undefined : t('uf.printNote')}>
                        <SettingRow id="print_font" label={t('uf.printFont')} help={t('uf.printFontHint')}>
                            <SelectBox aria-label={t('uf.printFont')} className={controlClass} value={v.print_font} data-testid="urdu-print-font" onChange={(e) => set('print_font', e.target.value)}>
                                <option value="">{t('uf.printFollow', { font: (print_shaper && print_fonts.includes(v.font) ? byId(v.font)?.label : byId(v.font)?.pdf_label) ?? '' })}</option>
                                {catalog.filter((c) => print_fonts.includes(c.id)).map((c) => <option key={c.id} value={c.id}>{label(c)}</option>)}
                            </SelectBox>
                        </SettingRow>
                        <SettingRow id="print_spacing" label={t('uf.printSpacing')}>
                            <SelectBox aria-label={t('uf.printSpacing')} className={controlClass} value={v.print_spacing} data-testid="urdu-print-spacing" onChange={(e) => set('print_spacing', e.target.value)}>
                                {(['compact', 'normal', 'wide'] as const).map((k) => <option key={k} value={k}>{t(`uf.spacing.${k}` as MessageKey)}</option>)}
                            </SelectBox>
                        </SettingRow>
                    </SettingsGroup>
                ) : null}

                <SettingsGroup title={t('uf.mine')}>
                    {v.enabled && v.user_override ? (
                        <SettingRow label={t('uf.mine.label')} help={t('uf.mineHint')}>
                            <SelectBox aria-label={t('uf.mine.label')} className={controlClass} value={v.mine} onChange={(e) => set('mine', e.target.value)} data-testid="urdu-font-mine">
                                <option value="">{t('uf.followLab')}</option>
                                {catalog.map((c) => <option key={c.id} value={c.id}>{label(c)}</option>)}
                            </SelectBox>
                        </SettingRow>
                    ) : (
                        <p className="px-4 py-3 text-[14px] text-ink-2 sm:px-5" data-testid="urdu-font-no-override">{t(v.enabled ? 'uf.noOverride' : 'uf.systemUsed')}</p>
                    )}
                </SettingsGroup>
            </div>
            <SaveBar form={form} testId="urdu-font-save" />
        </SettingsLayout>
    );
}
