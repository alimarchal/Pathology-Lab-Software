import { useCallback, useEffect, useId, useRef, useState, type ButtonHTMLAttributes, type KeyboardEvent, type ReactNode, type Ref } from 'react';
import { cn } from '@/lib/cn';

export interface TriggerProps {
    ref: Ref<HTMLButtonElement>;
    onClick: () => void;
    'aria-haspopup': 'dialog' | 'menu';
    'aria-expanded': boolean;
    'aria-controls': string | undefined;
}

interface PopoverProps {
    /** Render the trigger button; spread the received props onto it. */
    trigger: (props: TriggerProps, state: { open: boolean }) => ReactNode;
    /** Accessible name of the panel. */
    label: string;
    children: ReactNode | ((api: { close: () => void }) => ReactNode);
    align?: 'start' | 'end';
    /** "menu" enables arrow-key navigation over [role=menuitem] children. */
    role?: 'dialog' | 'menu';
    className?: string;
    panelClassName?: string;
    /** Open above the trigger instead of below. */
    placement?: 'bottom' | 'top';
}

/** Anchored panel: closes on Escape / outside press, returns focus to the trigger. Logical alignment (RTL safe). */
export function Popover({ trigger, label, children, align = 'start', role = 'dialog', className, panelClassName, placement = 'bottom' }: PopoverProps) {
    const [open, setOpen] = useState(false);
    const root = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);
    const panelId = useId();

    const close = useCallback(() => {
        setOpen(false);
        button.current?.focus();
    }, []);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: PointerEvent) => {
            if (root.current && !root.current.contains(e.target as Node) && !(e.target as Element).closest('[data-select-panel]')) setOpen(false);
        };
        const onKey = (e: globalThis.KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                close();
            }
        };
        document.addEventListener('pointerdown', onDown);
        document.addEventListener('keydown', onKey);
        if (role === 'menu') root.current?.querySelector<HTMLElement>('[role=menuitem]')?.focus();
        return () => {
            document.removeEventListener('pointerdown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open, close, role]);

    const onPanelKey = (e: KeyboardEvent<HTMLDivElement>) => {
        if (role !== 'menu') return;
        const items = Array.from(root.current?.querySelectorAll<HTMLElement>('[role=menuitem]:not([disabled])') ?? []);
        const i = items.indexOf(document.activeElement as HTMLElement);
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            items[(i + 1) % items.length]?.focus();
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            items[(i - 1 + items.length) % items.length]?.focus();
        } else if (e.key === 'Tab') setOpen(false);
    };

    return (
        <div ref={root} className={cn('relative inline-block', className)}>
            {trigger(
                {
                    ref: button,
                    onClick: () => setOpen((o) => !o),
                    'aria-haspopup': role,
                    'aria-expanded': open,
                    'aria-controls': open ? panelId : undefined,
                },
                { open },
            )}
            {open ? (
                <div
                    id={panelId}
                    role={role}
                    aria-label={label}
                    onKeyDown={onPanelKey}
                    className={cn(
                        'glass glass-panel anim-pop absolute z-40 max-w-[calc(100vw-1.5rem)] rounded-[14px] p-1.5 text-sm shadow-[var(--shadow-lg)]',
                        placement === 'bottom' ? 'top-full mt-2' : 'bottom-full mb-2',
                        align === 'end' ? 'end-0' : 'start-0',
                        panelClassName,
                    )}
                >
                    {typeof children === 'function' ? children({ close }) : children}
                </div>
            ) : null}
        </div>
    );
}

interface MenuItemProps extends ButtonHTMLAttributes<HTMLButtonElement> {
    icon?: ReactNode;
    danger?: boolean;
}

export function MenuItem({ icon, danger, className, children, ...rest }: MenuItemProps) {
    return (
        <button
            type="button"
            role="menuitem"
            className={cn(
                'flex h-9 w-full items-center gap-2.5 rounded-lg px-2.5 text-start text-[13px] font-medium transition hover:bg-hover focus-visible:bg-hover disabled:opacity-50',
                danger ? 'text-danger' : 'text-ink',
                className,
            )}
            {...rest}
        >
            {icon}
            <span className="min-w-0 flex-1 truncate">{children}</span>
        </button>
    );
}
