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
     * "right" = side sheet (logical: slides from the end edge), "start" = drawer from the start edge, "center" = modal dialog, "bottom" = bottom sheet,
     * "responsive-bottom" = bottom sheet below the md breakpoint, side sheet from md up (used by filter panels).
     */
    placement?: SheetPlacement;
    children: ReactNode;
    footer?: ReactNode;
    /** Translucent blurred surface (AI confirmation sheets, addendum 17b); solid fallback is in CSS. */
    glass?: boolean;
    /** Wider dialog (center placement only), for tables inside a dialog. */
    wide?: boolean;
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

export function Sheet({ open, onClose, title, description, placement = 'right', children, footer, glass, wide }: SheetProps) {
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
    const responsive = placement === 'responsive-bottom';
    const center = placement === 'center';

    return createPortal(
        <div
            className={cn(
                'no-print fixed inset-0 z-50 flex',
                center && 'items-end justify-center sm:items-center sm:p-6',   // below sm a centred dialog is a bottom sheet
                bottom && 'items-end justify-center',
                responsive && 'items-end justify-center md:items-stretch md:justify-end',
                placement === 'right' && 'justify-end',
                placement === 'start' && 'justify-start',
            )}
        >
            <div className={cn('anim-fade absolute inset-0', glass ? 'ai-backdrop' : 'bg-black/30 backdrop-blur-[2px]')} onClick={onClose} aria-hidden />
            <div
                ref={panel}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                tabIndex={-1}
                className={cn(
                    'relative flex flex-col shadow-[var(--shadow-lg)]',
                    glass ? 'ai-glass' : 'bg-surface',
                    center && 'anim-sheet max-h-[92dvh] w-full max-w-full rounded-t-2xl sm:anim-pop sm:max-h-full sm:rounded-2xl',
                    center && (wide ? 'sm:w-[920px]' : 'sm:w-[520px]'),
                    placement === 'right' && 'anim-slide h-full max-h-full w-[440px] max-w-full',
                    placement === 'start' && 'anim-drawer h-full max-h-full w-[300px] max-w-[88vw]',
                    bottom && 'anim-sheet max-h-[88dvh] w-full rounded-t-2xl',
                    responsive && 'anim-sheet max-h-[88dvh] w-full rounded-t-2xl md:anim-slide md:h-full md:max-h-full md:w-[440px] md:max-w-full md:rounded-none',
                )}
            >
                {bottom || responsive || center ? <div className={cn('mx-auto mt-2 h-1 w-9 rounded-full bg-line-strong', center ? 'sm:hidden' : 'md:hidden')} aria-hidden /> : null}
                <div className="flex items-start justify-between gap-4 px-5 pt-4 pb-3 sm:px-6 sm:pt-5">
                    <div className="min-w-0">
                        <h2 id={titleId} className="text-lg font-semibold tracking-tight text-ink">
                            {title}
                        </h2>
                        {description ? <p className="text-[13px] text-ink-3">{description}</p> : null}
                    </div>
                    <button onClick={onClose} aria-label={t('common.close')} className="-me-2 shrink-0 rounded-full p-2 text-ink-3 hover:bg-hover hover:text-ink">
                        <X className="size-4" aria-hidden />
                    </button>
                </div>
                <div className="flex-1 overflow-auto px-5 pb-5 focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-[var(--accent)] sm:px-6 sm:pb-6" tabIndex={0}>{children}</div>
                {footer ? <div className="flex flex-wrap justify-end gap-2 border-t border-line px-5 py-3 sm:px-6 sm:py-4">{footer}</div> : null}
            </div>
        </div>,
        document.body,
    );
}
