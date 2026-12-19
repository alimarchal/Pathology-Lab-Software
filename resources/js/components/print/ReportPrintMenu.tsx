import { ChevronDown, Printer, Contrast } from 'lucide-react';
import { Button, MenuItem, Popover } from '@/components/ui';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';

/**
 * Print a lab REPORT (not an invoice): opens the PDF for printing. "Print" follows the lab default colour setting (`for=print`);
 * "Black & white" always sends `colour_mode=mono`. Download / share / WhatsApp are separate and stay colour.
 * Needs `reports.print`; without it nothing is rendered.
 */
export function ReportPrintMenu({ reportId, size = 'md' }: { reportId: string; size?: 'sm' | 'md' }) {
    const { t } = useI18n();
    const { can } = usePermission();
    if (!can('reports.print')) return null;
    const open = (q: string, close: () => void) => { close(); window.open(`/reports/${reportId}/pdf?${q}`, '_blank', 'noopener'); };

    return (
        <Popover
            label={t('rp.menu')}
            align="end"
            panelClassName="w-64"
            className="no-print"
            trigger={(p) => (
                <Button {...p} size={size} icon={<Printer className="size-4" aria-hidden />} data-testid="report-print">
                    {t('print.button')}
                    <ChevronDown className="size-3.5 text-ink-3" aria-hidden />
                </Button>
            )}
        >
            {({ close }) => (
                <div className="flex flex-col gap-1">
                    <MenuItem icon={<Printer className="size-4 text-ink-3" aria-hidden />} onClick={() => open('for=print', close)} data-testid="report-print-default">{t('rp.print')}</MenuItem>
                    <MenuItem icon={<Contrast className="size-4 text-ink-3" aria-hidden />} onClick={() => open('colour_mode=mono', close)} data-testid="report-print-mono">{t('rp.printMono')}</MenuItem>
                    <p className="px-2.5 pt-1 pb-1.5 text-[12px] text-ink-3">{t('rp.menuHint')}</p>
                </div>
            )}
        </Popover>
    );
}
