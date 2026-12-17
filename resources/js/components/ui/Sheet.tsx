import { useEffect, useRef, type ReactNode } from 'react';
import { X } from 'lucide-react';
import { cn } from '@/lib/cn';

interface SheetProps {
    open: boolean;
    onClose: () => void;
    title: string;
    description?: string;
    /** "right" = side sheet, "center" = modal dialog */
    placement?: 'right' | 'center';
    children: ReactNode;
    footer?: ReactNode;
}

export function Sheet({ open, onClose, title, description, placement = 'right', children, footer }: SheetProps) {
    const panel = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
        document.addEventListener('keydown', onKey);
        panel.current?.focus();
        return () => document.removeEventListener('keydown', onKey);
    }, [open, onClose]);

    if (!open) return null;

    return (
        <div className={cn('fixed inset-0 z-50 flex', placement === 'right' ? 'justify-end' : 'items-center justify-center p-6')}>
            <div className="anim-fade absolute inset-0 bg-black/30 backdrop-blur-[2px]" onClick={onClose} aria-hidden />
            <div
                ref={panel}
                role="dialog"
                aria-modal="true"
                aria-label={title}
                tabIndex={-1}
                className={cn(
                    'relative flex max-h-full flex-col bg-surface shadow-[var(--shadow-lg)]',
                    placement === 'right' ? 'anim-slide h-full w-[440px] max-w-full' : 'anim-pop w-[520px] max-w-full rounded-2xl',
                )}
            >
                <div className="flex items-start justify-between gap-4 px-6 pt-5 pb-4">
                    <div>
                        <h2 className="text-lg font-semibold tracking-tight text-ink">{title}</h2>
                        {description ? <p className="text-[13px] text-ink-3">{description}</p> : null}
                    </div>
                    <button onClick={onClose} aria-label="Close" className="-mr-2 rounded-full p-2 text-ink-3 hover:bg-hover hover:text-ink">
                        <X className="size-4" />
                    </button>
                </div>
                <div className="flex-1 overflow-auto px-6 pb-6">{children}</div>
                {footer ? <div className="flex justify-end gap-2 border-t border-line px-6 py-4">{footer}</div> : null}
            </div>
        </div>
    );
}
