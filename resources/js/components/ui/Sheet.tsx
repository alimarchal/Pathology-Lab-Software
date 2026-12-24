import { useEffect, useId, useRef, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

export type SheetPlacement = 'right' | 'start' | 'center' | 'bottom' | 'responsive-bottom';

interface SheetProps {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: string;
    /**
     * "right" = side sheet (logical: slides from the end edge; a bottom sheet on phones), "start" = drawer from the start edge, "center" = modal dialog, "bottom" = bottom sheet,
     * "responsive-bottom" = the same as "right" (kept for filter panels).
     */
    placement?: SheetPlacement;
    children?: ReactNode;
    footer?: ReactNode;
    /** Wider dialog (center placement only), for tables inside a dialog. */
    wide?: boolean;
    /** Icon above the title and a centred header: alerts and confirmations. */
    icon?: ReactNode;
}

/** Open sheets (stacked ones count): the page behind is frozen (no scroll) and inert (no focus, no clicks, hidden from screen readers) while one is open. */
let openSheets = 0;
function lockBackground(): () => void {
    const root = document.getElementById('app');
    openSheets += 1;
    if (openSheets === 1) {
        document.body.style.overflow = 'hidden';
        root?.setAttribute('inert', '');
    }
    return () => {
        openSheets = Math.max(0, openSheets - 1);
        if (openSheets === 0) {
            document.body.style.overflow = '';
            root?.removeAttribute('inert');
        }
    };
}

const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';

export function Sheet({ open, onClose, title, description, placement = 'right', children, footer, wide, icon }: SheetProps) {
    const panel = useRef<HTMLDivElement>(null);
    const titleId = useId();
    const { t } = useI18n();
    const returnTo = useRef<Element | null>(null);

    useEffect(() => {
        if (!open) return;
        const unlock = lockBackground();
        returnTo.current = document.activeElement;
        const el = panel.current;
        const first = el?.querySelector<HTMLElement>('[data-autofocus]') ?? el?.querySelector<HTMLElement>(FOCUSABLE) ?? el;
        first?.focus();
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                onClose();
                return;
            }
            if (e.key !== 'Tab' || !el) return;
            const items = Array.from(el.querySelectorAll<HTMLElement>(FOCUSABLE)).filter((n) => n.offsetParent !== null);
            const firstEl = items[0];
            const lastEl = items[items.length - 1];
            if (!firstEl || !lastEl) return;
            if (e.shiftKey && document.activeElement === firstEl) {
                e.preventDefault();
                lastEl.focus();
            } else if (!e.shiftKey && document.activeElement === lastEl) {
                e.preventDefault();
                firstEl.focus();
            }
        };
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('keydown', onKey);
            unlock();
            if (returnTo.current instanceof HTMLElement) returnTo.current.focus();
        };
    }, [open, onClose]);

    if (!open) return null;

    const bottom = placement === 'bottom';
    const side = placement === 'right' || placement === 'responsive-bottom';
    const center = placement === 'center';
    const sheetOnPhone = bottom || side || center;

    return createPortal(
        <div
            className={cn(
                'no-print fixed inset-0 z-50 flex',
                center && 'items-end justify-center sm:items-center sm:p-6',   // below sm a centred dialog is a bottom sheet
                bottom && 'items-end justify-center',
                side && 'items-end justify-center md:items-stretch md:justify-end',
                placement === 'start' && 'justify-start',
            )}
        >
            <div className="glass-scrim anim-fade absolute inset-0" onClick={onClose} aria-hidden />
            <div
                ref={panel}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                tabIndex={-1}
                className={cn(
                    'glass glass-panel relative flex max-h-[92dvh] w-full flex-col overflow-hidden shadow-[var(--shadow-lg)] outline-none',
                    sheetOnPhone && 'rounded-t-[22px] pb-safe',
                    center && 'anim-dialog max-w-full sm:max-h-[min(88dvh,900px)] sm:rounded-[20px] sm:pb-0',
                    center && (icon ? 'sm:w-[400px]' : wide ? 'sm:w-[920px]' : 'sm:w-[520px]'),
                    side && 'anim-side md:h-full md:max-h-full md:w-[440px] md:max-w-full md:rounded-none md:border-s md:border-line md:pb-0',
                    placement === 'start' && 'anim-drawer h-full max-h-full w-[300px] max-w-[88vw] border-e border-line',
                    bottom && 'anim-sheet max-h-[88dvh]',
                )}
            >
                {sheetOnPhone ? <div className={cn('mx-auto mt-2 h-1 w-9 shrink-0 rounded-full bg-line-strong', center && 'sm:hidden', side && 'md:hidden')} aria-hidden /> : null}
                <div className={cn('flex shrink-0 gap-3 px-5 pt-4 pb-3 sm:px-6 sm:pt-5', icon ? 'flex-col items-center text-center' : 'items-start justify-between')}>
                    {icon}
                    <div className="min-w-0">
                        <h2 id={titleId} className="text-[19px] leading-snug font-semibold tracking-tight text-ink">
                            {title}
                        </h2>
                        {description ? <p className="mt-1 text-[14px] text-ink-2">{description}</p> : null}
                    </div>
                    {icon ? null : (
                        <button type="button" onClick={onClose} aria-label={t('common.close')} className="-me-2 -mt-1 grid size-9 shrink-0 place-items-center rounded-full bg-active text-ink-2 transition hover:text-ink">
                            <X className="size-4" aria-hidden />
                        </button>
                    )}
                </div>
                {children ? <div className="min-h-0 flex-1 overflow-auto overscroll-contain px-5 pb-5 focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-[var(--accent)] sm:px-6 sm:pb-6" tabIndex={0}>{children}</div> : null}
                {footer ? <div className={cn('flex shrink-0 flex-wrap gap-2 border-t border-line px-5 py-3 sm:px-6 sm:py-3.5', icon ? 'justify-center *:flex-1' : 'justify-end')}>{footer}</div> : null}
            </div>
        </div>,
        document.body,
    );
}
