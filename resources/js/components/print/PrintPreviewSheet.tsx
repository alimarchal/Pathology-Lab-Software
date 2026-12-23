import { useEffect, useRef, useState } from 'react';
import { Download, ExternalLink, Printer } from 'lucide-react';
import { Button, Sheet, useToast } from '@/components/ui';
import { api } from '@/lib/http';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';

export type PrintFormat = 'thermal' | 'a5' | 'a4';
export type PrintColour = 'colour' | 'mono';
const FORMATS: PrintFormat[] = ['thermal', 'a5', 'a4'];
const FORMAT_KEYS: Record<PrintFormat, MessageKey> = { thermal: 'cn.print.fmt.thermal', a5: 'cn.print.fmt.a5', a4: 'cn.print.fmt.a4' };

function Segmented<T extends string>({ label, value, options, onChange, testId }: { label: string; value: T; options: Array<{ id: T; label: string }>; onChange: (v: T) => void; testId: string }) {
    return (
        <div role="radiogroup" aria-label={label} data-testid={testId} className="inline-flex rounded-[10px] bg-surface-2 p-0.5 ring-1 ring-line">
            {options.map((o) => (
                <button
                    key={o.id}
                    type="button"
                    role="radio"
                    aria-checked={value === o.id}
                    data-testid={`${testId}-${o.id}`}
                    onClick={() => onChange(o.id)}
                    className={cn('h-8 rounded-[8px] px-3 text-[13px] font-medium whitespace-nowrap transition', value === o.id ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}
                >
                    {o.label}
                </button>
            ))}
        </div>
    );
}

/**
 * Print preview for an invoice or receipt: the same PDF endpoint in an iframe, switchable between thermal 80 mm / A5 / A4 and colour / black and white.
 * The last paper format is remembered per person (user preferences); people with settings.update can make the current one the lab default.
 */
export function PrintPreviewSheet({ open, onClose, url, kind }: { open: boolean; onClose: () => void; url: string; kind: 'invoice' | 'receipt' }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const frame = useRef<HTMLIFrameElement>(null);
    const [format, setFormat] = useState<PrintFormat | null>(null);
    const [colour, setColour] = useState<PrintColour>('colour');
    const [turn, setTurn] = useState<'portrait' | 'landscape'>('portrait');

    useEffect(() => {
        if (!open) return;
        let live = true;
        api.get<{ format: PrintFormat; colour_mode: PrintColour; orientation?: 'portrait' | 'landscape' }>('/print/options', { kind })
            .then((r) => {
                if (!live) return;
                setFormat(r.format);
                setColour(r.colour_mode);
                setTurn(r.orientation ?? 'portrait');
            })
            .catch(() => {
                if (!live) return;
                setFormat(kind === 'receipt' ? 'thermal' : 'a4');
            });
        return () => {
            live = false;
        };
    }, [open, kind]);

    const withParams = (extra: Record<string, string>) => {
        const q = new URLSearchParams({ format: format ?? 'a4', colour_mode: colour, ...(format === 'thermal' ? {} : { orientation: turn }), ...extra });
        return `${url}${url.includes('?') ? '&' : '?'}${q.toString()}`;
    };

    const pick = (f: PrintFormat) => {
        setFormat(f);
        api.put('/account/preferences', { print_format: f }).catch(() => undefined);
    };

    const print = () => {
        try {
            frame.current?.contentWindow?.focus();
            frame.current?.contentWindow?.print();
        } catch {
            window.open(withParams({ for: 'print' }), '_blank', 'noopener');
        }
    };

    const makeDefault = async () => {
        if (!format) return;
        try {
            await api.put('/print/default-format', { format });
            toast.success(t('cn.print.defaultSaved'));
        } catch {
            toast.error(t('cn.print.defaultFailed'));
        }
    };

    return (
        <Sheet
            open={open}
            onClose={onClose}
            placement="center"
            wide
            title={t('cn.print.preview')}
            footer={
                <>
                    {can('settings.update') ? (
                        <Button variant="ghost" onClick={() => void makeDefault()} data-testid="print-make-default" className="me-auto">
                            {t('cn.print.setDefault')}
                        </Button>
                    ) : null}
                    <a href={withParams({ download: '1' })} download data-testid="print-download" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface-2 px-4 text-sm font-medium text-ink ring-1 ring-line hover:bg-hover">
                        <Download className="size-4" aria-hidden />
                        {t('cn.print.download')}
                    </a>
                    <Button onClick={print} disabled={format === null} data-testid="print-now" icon={<Printer className="size-4" aria-hidden />}>
                        {t('cn.print.print')}
                    </Button>
                </>
            }
        >
            <div className="flex flex-col gap-3">
                <div className="flex flex-wrap items-center gap-3">
                    <Segmented<PrintFormat> label={t('cn.print.format')} testId="print-format" value={format ?? 'a4'} onChange={pick} options={FORMATS.map((f) => ({ id: f, label: t(FORMAT_KEYS[f]) }))} />
                    {format !== 'thermal' ? (
                        <Segmented<'portrait' | 'landscape'>
                            label={t('cn.print.orientation')}
                            testId="print-orientation"
                            value={turn}
                            onChange={setTurn}
                            options={[{ id: 'portrait', label: t('print.portrait') }, { id: 'landscape', label: t('print.landscape') }]}
                        />
                    ) : null}
                    <Segmented<PrintColour>
                        label={t('cn.print.colourMode')}
                        testId="print-colour"
                        value={colour}
                        onChange={setColour}
                        options={[{ id: 'colour', label: t('cn.print.colour') }, { id: 'mono', label: t('cn.print.mono') }]}
                    />
                </div>
                <div className="overflow-hidden rounded-xl bg-surface-2 ring-1 ring-line">
                    {format === null ? (
                        <div className="grid h-[56dvh] place-items-center text-sm text-ink-3">{t('cn.print.loading')}</div>
                    ) : (
                        <iframe ref={frame} key={`${format}-${colour}-${turn}`} title={t('cn.print.preview')} src={withParams({ for: 'view' })} data-testid="print-frame" className="h-[56dvh] w-full bg-white sm:h-[62dvh]" />
                    )}
                </div>
                <a href={withParams({ for: 'print' })} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 self-start text-[13px] text-accent underline">
                    <ExternalLink className="size-3.5" aria-hidden />
                    {t('cn.print.openTab')}
                </a>
            </div>
        </Sheet>
    );
}
