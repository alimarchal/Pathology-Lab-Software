import { useCallback, useEffect, useRef, useState } from 'react';
import { httpBlob, HttpError } from '@/lib/http';

export type Orientation = 'auto' | 'portrait' | 'landscape';

export interface PrintOptions {
    orientation?: Orientation;
    /** Visible column count; `auto` goes landscape above 7 columns (same rule as the server PDF). */
    columns?: number;
    /** Browser tab/PDF file title while printing. */
    title?: string;
    /**
     * Print ONLY the element tree that contains `.print-scope` (a DataList's print area) and hide the rest of the page.
     * Default false = print the whole page (use `.no-print` to exclude parts).
     */
    scoped?: boolean;
    /** "Printed on ... by ..." text for the page-foot margin box (left), next to "Page X of Y". */
    footer?: string;
}

export function resolveOrientation(o: Orientation, columns = 0): 'portrait' | 'landscape' {
    return o === 'auto' ? (columns > 7 ? 'landscape' : 'portrait') : o;
}

/**
 * Browser printing with a guaranteed A4 page box: sets `@page { size: A4 <orientation>; margin: 12mm 10mm 16mm }` for the duration of the print and
 * removes it afterwards. The stylesheet is created through the CSSOM (adoptedStyleSheets), so it works under a strict CSP.
 * Margins are >= 10 mm; header/footer margin boxes ("Page X of Y") live in app.css.
 */
export function usePrint(): { print: (opts?: PrintOptions) => void; printing: boolean } {
    const [printing, setPrinting] = useState(false);
    const sheet = useRef<CSSStyleSheet | null>(null);

    const cleanup = useCallback(() => {
        if (sheet.current) {
            document.adoptedStyleSheets = document.adoptedStyleSheets.filter((s) => s !== sheet.current);
            sheet.current = null;
        }
        document.documentElement.classList.remove('printing-scoped');
        setPrinting(false);
    }, []);

    useEffect(() => {
        window.addEventListener('afterprint', cleanup);
        return () => window.removeEventListener('afterprint', cleanup);
    }, [cleanup]);

    const print = useCallback(
        (opts: PrintOptions = {}) => {
            cleanup();
            const orientation = resolveOrientation(opts.orientation ?? 'auto', opts.columns);
            const s = new CSSStyleSheet();
            const foot = opts.footer ? ` @bottom-left { content: ${JSON.stringify(opts.footer)}; font: 8pt -apple-system, 'Segoe UI', Arial, sans-serif; color: #000; }` : '';
            s.replaceSync(`@page { size: A4 ${orientation}; margin: 12mm 10mm 16mm;${foot} }`);
            document.adoptedStyleSheets = [...document.adoptedStyleSheets, s];
            sheet.current = s;
            const previous = document.title;
            if (opts.title) document.title = opts.title;
            document.documentElement.classList.toggle('printing-scoped', opts.scoped === true);
            setPrinting(true);
            // two frames: let React flush `printing` and the print-only markup before the dialog snapshots the page
            requestAnimationFrame(() =>
                requestAnimationFrame(() => {
                    window.print();
                    document.title = previous;
                }),
            );
        },
        [cleanup],
    );

    return { print, printing };
}

export interface PdfColumn {
    key: string;
    label: string;
    align?: 'left' | 'right' | 'center';
    /** relative width weight 0.3 .. 10 */
    width?: number;
}

export interface TablePdfRequest {
    title: string;
    /** "Label": "value" pairs printed as one "Filters: ..." line; empty values are skipped by the server. */
    filters?: Record<string, string>;
    columns: PdfColumn[];
    rows: Array<Record<string, string | number | boolean | null>>;
    orientation?: 'auto' | 'P' | 'L';
}

/**
 * Exact A4 PDF from the server (POST /print/table, permission reports.print, 20/min). The UI sends the rows it is showing (max 5000).
 * `open` shows the PDF in a new tab, `download` saves it.
 */
export function useServerPdf(): {
    busy: boolean;
    error: string | null;
    open: (req: TablePdfRequest) => Promise<void>;
    download: (req: TablePdfRequest) => Promise<void>;
} {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const run = useCallback(async (req: TablePdfRequest, mode: 'open' | 'download') => {
        setBusy(true);
        setError(null);
        // open the tab synchronously so popup blockers allow it, then point it at the blob
        const tab = mode === 'open' ? window.open('', '_blank') : null;
        try {
            const { blob, filename } = await httpBlob('POST', '/print/table', { body: req });
            const url = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
            if (tab) tab.location.href = url;
            else {
                const a = document.createElement('a');
                a.href = url;
                a.download = filename ?? `${req.title}.pdf`;
                document.body.appendChild(a);
                a.click();
                a.remove();
            }
            window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
        } catch (e) {
            tab?.close();
            const msg = e instanceof HttpError ? e.message : e instanceof Error ? e.message : 'PDF failed';
            setError(msg);
            throw e;
        } finally {
            setBusy(false);
        }
    }, []);

    return { busy, error, open: (r) => run(r, 'open'), download: (r) => run(r, 'download') };
}
