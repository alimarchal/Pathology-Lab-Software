import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Printer, ImageOff } from 'lucide-react';
import { Badge, Button, Sheet, useToast } from '@/components/ui';
import { useLabError } from '@/components/lab/badges';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { api } from '@/lib/http';
import { cn } from '@/lib/cn';

export interface SheetImage {
    id: string;
    kind: string;
    label: string | null;
    instrument: string | null;
    print_on_report: boolean;
    width: number | null;
    height: number | null;
    thumb_url: string;
    url: string;
}

interface Props {
    images: SheetImage[];
    canEdit: boolean;
    /** Called after a toggle so a screen can refresh; default reloads the `sheet` prop. */
    onChanged?: () => void;
    testId?: string;
}

/** Thumbnails of machine pictures (histograms, scattergram, ECG...) with a per-picture "print on report" switch and a full-size viewer. */
export function ImageStrip({ images, canEdit, onChanged, testId = 'image-strip' }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [view, setView] = useState<SheetImage | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [broken, setBroken] = useState<Record<string, boolean>>({});

    const toggle = async (i: SheetImage) => {
        setBusy(i.id);
        try {
            await api.patch(`/lab/analyzer/images/${i.id}`, { print_on_report: !i.print_on_report });
            toast.success(t('an.img.toggled'));
            if (onChanged) onChanged();
            else router.reload({ only: ['sheet'] });
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(null);
        }
    };

    if (images.length === 0) return null;
    return (
        <section aria-label={t('an.img.title')} className="border-t border-line bg-surface-2 px-4 py-3" data-testid={testId}>
            <h3 className="mb-2 text-[13px] font-semibold text-ink-2">{t('an.img.title')}</h3>
            <ul className="flex flex-wrap gap-3">
                {images.map((i) => {
                    const title = i.kind === 'other' ? (i.label ?? t('an.kind.other')) : t(`an.kind.${i.kind}` as MessageKey);
                    return (
                        <li key={i.id} className="flex w-[168px] flex-col gap-1.5 rounded-xl border border-line bg-surface p-2" data-testid="analyzer-image" data-kind={i.kind}>
                            <button type="button" onClick={() => setView(i)} className="group relative block h-[96px] w-full overflow-hidden rounded-lg bg-white focus-visible:outline-2" aria-label={`${t('an.img.open')}: ${title}`}>
                                {broken[i.id] ? <ImageOff className="mx-auto mt-8 size-6 text-ink-3" aria-hidden /> : <img src={i.thumb_url} alt={title} loading="lazy" className="size-full object-contain" onError={() => setBroken((b) => ({ ...b, [i.id]: true }))} />}
                            </button>
                            <div className="min-w-0 text-[12px] leading-tight">
                                <p className="truncate font-medium text-ink" title={title}>{title}</p>
                                {i.instrument ? <p className="truncate text-ink-3">{t('an.img.from', { name: i.instrument })}</p> : null}
                            </div>
                            <label className={cn('inline-flex items-center gap-2 text-[12px]', canEdit ? 'cursor-pointer' : 'opacity-70')}>
                                <input
                                    type="checkbox" className="size-[18px] accent-[var(--accent)]" checked={i.print_on_report} disabled={!canEdit || busy === i.id}
                                    onChange={() => void toggle(i)} data-testid="print-toggle" aria-label={`${t('an.img.print')}: ${title}`}
                                />
                                <Printer className="size-3.5 text-ink-3" aria-hidden />{t('an.img.print')}
                            </label>
                        </li>
                    );
                })}
            </ul>
            <Sheet open={view !== null} onClose={() => setView(null)} placement="center" title={view ? (view.kind === 'other' ? (view.label ?? t('an.kind.other')) : t(`an.kind.${view.kind}` as MessageKey)) : ''} footer={<Button onClick={() => setView(null)}>{t('common.close')}</Button>}>
                {view ? (
                    <div className="flex w-full flex-col items-start gap-2">
                        <img src={view.url} alt={view.kind === 'other' ? (view.label ?? t('an.kind.other')) : t(`an.kind.${view.kind}` as MessageKey)} className="max-h-[52vh] w-full rounded-lg bg-white object-contain" />
                        <Badge tone={view.print_on_report ? 'success' : 'neutral'}>{view.print_on_report ? t('an.img.printOn') : t('an.img.printOff')}</Badge>
                    </div>
                ) : null}
            </Sheet>
        </section>
    );
}
