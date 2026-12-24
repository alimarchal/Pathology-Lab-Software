import { useState } from 'react';
import { FileDown, Printer } from 'lucide-react';
import { Button, IconButton, MenuItem, Popover, useToast } from '@/components/ui';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { usePrintStamp } from '@/components/print/usePrintStamp';
import { usePrint, useServerPdf, type Orientation, type TablePdfRequest } from '@/components/print/usePrint';

/** The last chosen direction is kept on this computer. */
const REMEMBER = 'lab.print.orientation';

interface Props {
    /** Printed page title. */
    title: string;
    /** Number of visible columns (drives `auto` orientation). */
    columns?: number;
    /** When given, the menu also offers an exact server PDF (needs `reports.print`). Build it lazily: it is only called on click. */
    serverPdf?: () => TablePdfRequest;
    /** Print only the DataList print area, hiding the rest of the page (DataList sets this). */
    scoped?: boolean;
    /** Compact icon-only trigger (list toolbars). */
    iconOnly?: boolean;
}

/**
 * Print menu: orientation (Auto / Portrait / Landscape), "Print this view" (browser, print stylesheet) and "PDF (exact A4)" (server).
 * Anything marked `.no-print` disappears; DataList renders its print-only table automatically.
 */
export function PrintButton({ title, columns, serverPdf, iconOnly, scoped }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const { print } = usePrint();
    const stamp = usePrintStamp();
    const pdf = useServerPdf();
    const [orientation, setOrientation] = useState<Orientation>(() => {
        const last = window.localStorage.getItem(REMEMBER);
        return last === 'portrait' || last === 'landscape' ? last : 'auto';
    });
    const choose = (o: Orientation) => {
        setOrientation(o);
        window.localStorage.setItem(REMEMBER, o);
    };
    const canPdf = Boolean(serverPdf) && can('reports.print');

    return (
        <Popover
            label={t('print.menu')}
            align="end"
            panelClassName="w-60"
            className="no-print"
            trigger={(p) => iconOnly ? (
                <IconButton {...p} label={t('print.button')} icon={<Printer className="size-4" aria-hidden />} className="size-9 bg-surface text-ink shadow-sm" />
            ) : (
                <Button {...p} icon={<Printer className="size-4" aria-hidden />} title={t('print.button')}>
                    <span className="max-sm:sr-only">{t('print.button')}</span>
                </Button>
            )}
        >
            {({ close }) => (
                <div className="flex flex-col gap-1">
                    <fieldset className="px-2 pt-1 pb-2">
                        <legend className="mb-1 text-[11px] font-semibold tracking-wide text-ink-3 uppercase">{t('print.orientation')}</legend>
                        <div className="flex gap-1 rounded-[10px] bg-active p-0.5" role="radiogroup" aria-label={t('print.orientation')}>
                            {(['auto', 'portrait', 'landscape'] as const).map((o) => (
                                <button
                                    key={o}
                                    type="button"
                                    role="radio"
                                    aria-checked={orientation === o}
                                    onClick={() => choose(o)}
                                    className={`h-7 flex-1 rounded-lg px-2 text-[12px] font-medium transition ${orientation === o ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink'}`}
                                >
                                    {t(`print.${o}`)}
                                </button>
                            ))}
                        </div>
                    </fieldset>
                    <MenuItem
                        icon={<Printer className="size-4 text-ink-3" aria-hidden />}
                        onClick={() => {
                            close();
                            print({ orientation, columns, title, scoped, footer: stamp.footer });
                        }}
                    >
                        {t('print.browser')}
                    </MenuItem>
                    {canPdf && serverPdf ? (
                        <MenuItem
                            icon={<FileDown className="size-4 text-ink-3" aria-hidden />}
                            disabled={pdf.busy}
                            onClick={() => {
                                const req = { ...serverPdf(), orientation: orientation === 'auto' ? 'auto' : orientation === 'portrait' ? 'P' : 'L' } as TablePdfRequest;
                                close();
                                void toast.promise(pdf.open(req), { loading: t('print.pdf.working'), success: t('print.pdf.done'), error: (e) => (e instanceof Error ? e.message : t('common.error')) }).catch(() => undefined);
                            }}
                        >
                            {t('print.pdf')}
                        </MenuItem>
                    ) : null}
                </div>
            )}
        </Popover>
    );
}
