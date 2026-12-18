import { useEffect, useMemo, useRef, useState } from 'react';
import { ImagePlus, Trash2 } from 'lucide-react';
import { Input, Textarea } from '@/components/ui';
import { Button } from '@/components/ui';
import { cn } from '@/lib/cn';
import { post, ApiError } from '../api';
import { useT } from '../i18n';
import type { Payload } from '../types';
import { Notice, PageTitle, StepFooter } from '../ui';
import type { Key } from '../strings.en';
import type { StepProps } from './shared';

const PRESETS = ['classic', 'modern', 'compact'] as const;

export default function Branding({ s, merge, go, prev, next }: StepProps) {
    const { t } = useT();
    const c = s.company!;
    const [title, setTitle] = useState(c.name);
    const [details, setDetails] = useState([c.phone, c.email, [c.address, c.city].filter(Boolean).join(', ')].filter(Boolean).join('\n'));
    const [footer, setFooter] = useState('This report is electronically generated and valid without a signature unless stated otherwise.');
    const [accent, setAccent] = useState(s.branding?.accent ?? '#0B5FA5');
    const [preset, setPreset] = useState<(typeof PRESETS)[number]>((s.branding?.preset as (typeof PRESETS)[number]) ?? 'classic');
    const [logo, setLogo] = useState<File | null>(null);
    const [logoErr, setLogoErr] = useState<string | null>(null);
    const [busy, setBusy] = useState<'save' | 'skip' | null>(null);
    const [err, setErr] = useState<string | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const url = useMemo(() => (logo ? URL.createObjectURL(logo) : null), [logo]);
    useEffect(() => () => { if (url) URL.revokeObjectURL(url); }, [url]);

    const pick = (f: File | undefined) => {
        if (!f) return;
        if (!['image/png', 'image/jpeg', 'image/webp'].includes(f.type) || f.size > 4 * 1024 * 1024) {
            setLogoErr(t('br.logo.bad'));
            setLogo(null);
            return;
        }
        setLogoErr(null);
        setLogo(f);
    };

    const save = async (skip: boolean) => {
        setBusy(skip ? 'skip' : 'save');
        setErr(null);
        try {
            const fd = new FormData();
            if (skip) fd.append('skip', '1');
            else {
                fd.append('header_title', title);
                fd.append('header_details', details);
                fd.append('footer_text', footer);
                fd.append('accent_color', accent);
                fd.append('layout_preset', preset);
                if (logo) fd.append('logo', logo);
            }
            merge(await post<Payload>('branding', fd));
            if (next) go(next);
        } catch (x) {
            if (x instanceof ApiError) {
                setErr(x.errors.logo?.[0] ?? x.errors.accent_color?.[0] ?? x.message);
            } else setErr(t('common.error.generic'));
        } finally {
            setBusy(null);
        }
    };

    const lines = details.split('\n').filter(Boolean);
    return (
        <div>
            <PageTitle title={t('br.title')} lead={t('br.lead')} />
            <div className="grid gap-6 lg:grid-cols-2">
                <div className="grid min-w-0 content-start gap-4">
                    <div>
                        <p className="mb-1.5 text-[13px] font-medium text-ink-2">{t('br.logo')}</p>
                        <div className="flex flex-wrap items-center gap-3 rounded-xl bg-surface-2/60 p-3 ring-1 ring-line">
                            <div className="grid h-16 w-28 shrink-0 place-items-center overflow-hidden rounded-lg bg-surface ring-1 ring-line">
                                {url ? <img src={url} alt="" className="max-h-full max-w-full object-contain" /> : <ImagePlus className="size-6 text-ink-3" aria-hidden />}
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button variant="secondary" size="sm" onClick={() => input.current?.click()}>
                                    {logo ? t('br.logo.change') : t('br.logo.choose')}
                                </Button>
                                {logo ? (
                                    <Button variant="ghost" size="sm" onClick={() => setLogo(null)} icon={<Trash2 className="size-3.5" aria-hidden />}>
                                        {t('br.logo.remove')}
                                    </Button>
                                ) : null}
                            </div>
                            <input ref={input} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" aria-label={t('br.logo')} data-testid="logo-input" onChange={(e) => pick(e.target.files?.[0])} />
                        </div>
                        <p className={cn('mt-1.5 text-xs', logoErr ? 'text-danger' : 'text-ink-3')} role={logoErr ? 'alert' : undefined}>{logoErr ?? t('br.logo.hint')}</p>
                    </div>
                    <Input label={t('br.header_title')} value={title} onChange={(e) => setTitle(e.target.value)} maxLength={120} />
                    <Textarea label={t('br.header_details')} value={details} onChange={(e) => setDetails(e.target.value)} rows={3} maxLength={400} />
                    <Textarea label={t('br.footer')} value={footer} onChange={(e) => setFooter(e.target.value)} rows={2} maxLength={300} />
                    <div className="flex items-end gap-3">
                        <label className="flex flex-col gap-1.5 text-[13px] font-medium text-ink-2" htmlFor="accent-picker">
                            {t('br.accent')}
                            <input id="accent-picker" type="color" value={accent} onChange={(e) => setAccent(e.target.value.toUpperCase())} className="h-10 w-16 cursor-pointer rounded-lg bg-surface p-1 ring-1 ring-line-strong" />
                        </label>
                        <div className="w-32">
                            <Input label="HEX" value={accent} onChange={(e) => setAccent(e.target.value)} maxLength={7} dir="ltr" aria-label="HEX" error={/^#[0-9a-fA-F]{6}$/.test(accent) ? undefined : '#RRGGBB'} />
                        </div>
                    </div>
                    <fieldset>
                        <legend className="mb-2 text-[13px] font-medium text-ink-2">{t('br.preset')}</legend>
                        <div className="grid gap-2 sm:grid-cols-3" role="radiogroup">
                            {PRESETS.map((p) => (
                                <label key={p} className={cn('cursor-pointer rounded-xl p-3 ring-1 transition has-[:focus-visible]:shadow-[var(--ring)]', preset === p ? 'bg-accent-soft ring-2 ring-[var(--accent)]' : 'bg-surface-2/60 ring-line hover:bg-hover')}>
                                    <input type="radio" name="preset" value={p} checked={preset === p} onChange={() => setPreset(p)} className="sr-only" />
                                    <span className="block text-sm font-semibold text-ink">{t(`br.preset.${p}` as Key)}</span>
                                    <span className={cn('block text-xs', preset === p ? 'text-ink' : 'text-ink-3')}>{t(`br.preset.${p}.d` as Key)}</span>
                                </label>
                            ))}
                        </div>
                    </fieldset>
                </div>

                <div className="min-w-0">
                    <p className="mb-1.5 text-[13px] font-medium text-ink-2" id="preview-h">{t('br.preview')}</p>
                    <div aria-labelledby="preview-h" dir="ltr" className="overflow-hidden rounded-xl bg-white text-[#1d1d1f] shadow-md ring-1 ring-line" data-testid="header-preview">
                        <div className={cn('flex items-start gap-3 p-4', preset === 'compact' ? 'py-2' : '')} style={preset === 'modern' ? { background: `${accent}14` } : undefined}>
                            {url ? <img src={url} alt="" className="max-h-14 max-w-[110px] object-contain" /> : <div className="grid size-12 shrink-0 place-items-center rounded-lg text-lg font-bold text-white" style={{ background: accent }} aria-hidden>{(title || 'L').slice(0, 1).toUpperCase()}</div>}
                            <div className="min-w-0 flex-1">
                                <p className={cn('truncate font-bold', preset === 'compact' ? 'text-[14px]' : 'text-[17px]')} style={{ color: accent }}>{title || '—'}</p>
                                {lines.map((l) => (
                                    <p key={l} className="truncate text-[11px] text-[#515154]">{l}</p>
                                ))}
                            </div>
                        </div>
                        <div style={{ height: preset === 'modern' ? 5 : 2, background: accent }} />
                        <div className={cn('border-b px-4 text-[11px] text-[#515154]', preset === 'compact' ? 'py-1' : 'py-2.5', preset === 'classic' ? 'm-3 border' : '')}>{t('br.preview.patient')}</div>
                        <div className="space-y-1.5 px-4 pt-3 pb-4">
                            {[70, 55, 62].map((w) => (
                                <div key={w} className="h-2 rounded bg-[#e8e8ed]" style={{ width: `${w}%` }} />
                            ))}
                        </div>
                        <p className="border-t px-4 py-2 text-center text-[10px] text-[#6e6e73]">{footer}</p>
                    </div>
                    <p className="mt-3 text-[13px] text-ink-3">{t('br.later')}</p>
                </div>
            </div>
            {err ? <div className="mt-4"><Notice tone="danger" role="alert">{err}</Notice></div> : null}
            <StepFooter
                onBack={() => prev && go(prev)}
                onNext={() => void save(false)}
                nextLabel={t('br.save')}
                busy={busy === 'save'}
                nextDisabled={!/^#[0-9a-fA-F]{6}$/.test(accent) || busy !== null}
                extra={
                    <Button variant="ghost" size="lg" onClick={() => void save(true)} loading={busy === 'skip'} className="w-full sm:w-auto">
                        {t('common.skip')}
                    </Button>
                }
            />
        </div>
    );
}
