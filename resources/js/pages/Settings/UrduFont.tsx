import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { Check } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, CardHeader, Select, Switch, useToast } from '@/components/ui';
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
    company: { font: string; user_override: boolean };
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
        <div data-urdu-preview={font} lang="ur" dir="rtl" className="rounded-xl bg-surface-2/70 p-5 ring-1 ring-line" data-testid="urdu-preview">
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

export default function UrduFontPage({ catalog, sample, default: def, company, mine, can_company }: Props) {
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
        <AppLayout title={t('ad.settings.i.urdu_font')}>
            <div className="mx-auto flex max-w-3xl flex-col gap-6">
                <p className="text-[14px] text-ink-2">{t('uf.lead')}</p>
                <FormAlert message={error} />

                <Card>
                    <CardHeader title={t('uf.company')} description={can_company ? t('uf.companyHint') : undefined} />
                    <div className="flex flex-col gap-5 px-6 pb-6">
                        {can_company ? (
                            <>
                                <fieldset className="flex flex-col gap-2" data-testid="urdu-font-list">
                                    <legend className="mb-1 text-[13px] font-medium text-ink-2">{t('uf.choose')}</legend>
                                    {catalog.map((c) => (
                                        <label key={c.id} className={cn('flex cursor-pointer items-start gap-3 rounded-xl p-3 ring-1 transition has-[:focus-visible]:ring-2', font === c.id ? 'bg-accent-soft ring-[var(--accent)]' : 'bg-surface ring-[var(--border)] hover:bg-hover')}>
                                            <input type="radio" name="urdu-font" value={c.id} checked={font === c.id} className="mt-1.5 accent-[var(--accent)]" onChange={() => { setFont(c.id); setShown(c.id); }} data-testid={`urdu-font-${c.id}`} />
                                            <span className="min-w-0 flex-1">
                                                <span className="flex flex-wrap items-center gap-2 text-[15px] font-medium text-ink">
                                                    <bdi dir="ltr" className="ltr-iso">{c.label}</bdi>
                                                    {c.id === def ? <Badge tone="accent">{t('uf.default')}</Badge> : null}
                                                </span>
                                                <span className="block text-[12px] text-ink-3">
                                                    {t(`uf.kind.${c.kind}` as MessageKey)} · {c.pdf_same ? t('uf.pdfSame') : t('uf.pdfSub', { font: c.pdf_label })}
                                                </span>
                                            </span>
                                            {font === c.id ? <Check className="mt-1 size-4 shrink-0 text-accent" aria-hidden /> : null}
                                        </label>
                                    ))}
                                </fieldset>
                                <div className="flex items-center justify-between gap-4">
                                    <div>
                                        <p className="text-[14px] font-medium text-ink">{t('uf.override')}</p>
                                        <p className="text-[12px] text-ink-3">{t('uf.overrideHint')}</p>
                                    </div>
                                    <Switch checked={override} onChange={setOverride} label={t('uf.override')} />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button variant="primary" disabled={busy || !dirty} onClick={() => void run(() => api.put('/settings/urdu-font', { font, user_override: override }), mine.choice ?? font)} data-testid="urdu-font-save">{t('uf.save')}</Button>
                                    <Button disabled={busy || (company.font === def && font === def)} onClick={() => { setFont(def); setShown(def); void run(() => api.put('/settings/urdu-font', { font: null, user_override: override }), mine.choice ?? def); }} data-testid="urdu-font-reset">{t('uf.reset')}</Button>
                                </div>
                            </>
                        ) : (
                            <p className="text-[14px] text-ink-2" data-testid="urdu-font-company-readonly">
                                <bdi dir="ltr" className="ltr-iso">{byId(company.font)?.label}</bdi>
                            </p>
                        )}
                    </div>
                </Card>

                <Card>
                    <CardHeader title={t('uf.mine')} description={t('uf.mineHint')} />
                    <div className="flex flex-col gap-4 px-6 pb-6">
                        {company.user_override ? (
                            <>
                                <Select
                                    label={t('uf.mine.label')}
                                    value={mineChoice}
                                    onChange={(e) => { setMineChoice(e.target.value); setShown(e.target.value || company.font); }}
                                    options={[{ value: '', label: t('uf.followLab') }, ...catalog.map((c) => ({ value: c.id, label: label(c) }))]}
                                    data-testid="urdu-font-mine"
                                />
                                <div className="flex gap-2">
                                    <Button variant="primary" disabled={busy || mineChoice === (mine.choice ?? '')} onClick={() => void run(() => api.put('/settings/urdu-font/me', { font: mineChoice === '' ? null : mineChoice }), mineChoice === '' ? company.font : mineChoice)} data-testid="urdu-font-mine-save">{t('uf.save')}</Button>
                                    <Button disabled={busy || (mine.choice === null && mineChoice === '')} onClick={() => { setMineChoice(''); setShown(company.font); void run(() => api.put('/settings/urdu-font/me', { font: null }), company.font); }}>{t('uf.reset')}</Button>
                                </div>
                            </>
                        ) : (
                            <p className="text-[14px] text-ink-2" data-testid="urdu-font-no-override">{t('uf.noOverride')}</p>
                        )}
                    </div>
                </Card>

                <Card>
                    <CardHeader title={t('uf.preview')} />
                    <div className="px-6 pb-6">
                        <Preview font={shown} sample={sample} />
                    </div>
                </Card>
            </div>
        </AppLayout>
    );
}
