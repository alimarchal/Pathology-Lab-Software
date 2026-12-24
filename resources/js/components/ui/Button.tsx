import { forwardRef, type ButtonHTMLAttributes, type ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { cn } from '@/lib/cn';

type Variant = 'primary' | 'secondary' | 'ghost' | 'danger';
type Size = 'sm' | 'md' | 'lg';

export interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
    variant?: Variant;
    size?: Size;
    icon?: ReactNode;
    loading?: boolean;
}

const variants: Record<Variant, string> = {
    primary: 'bg-accent-solid text-white hover:brightness-110 active:brightness-95 shadow-sm',
    secondary: 'bg-surface text-ink shadow-sm hover:bg-hover active:bg-active',
    ghost: 'text-ink-2 hover:bg-hover hover:text-ink active:bg-active',
    danger: 'bg-danger-solid text-white hover:brightness-110 active:brightness-95 shadow-sm',
};
const sizes: Record<Size, string> = {
    sm: 'h-8 px-3 text-[13px] gap-1.5',
    md: 'h-9 px-4 text-sm gap-2',
    lg: 'h-11 px-5 text-[15px] gap-2',
};

export function buttonClass(variant: Variant = 'secondary', size: Size = 'md', className?: string): string {
    return cn(
        'inline-flex shrink-0 items-center justify-center rounded-[10px] font-medium transition active:scale-[0.98] disabled:pointer-events-none disabled:opacity-50',
        variants[variant],
        sizes[size],
        className,
    );
}

export const Button = forwardRef<HTMLButtonElement, ButtonProps>(function Button(
    { variant = 'secondary', size = 'md', icon, loading, className, children, disabled, type = 'button', ...rest },
    ref,
) {
    return (
        <button
            ref={ref}
            type={type}
            disabled={disabled || loading}
            className={buttonClass(variant, size, className)}
            {...rest}
        >
            {loading ? (
                <span className="size-4 animate-spin rounded-full border-2 border-current border-r-transparent" aria-hidden />
            ) : (
                icon
            )}
            {children}
        </button>
    );
});

/** An Inertia link that looks like a Button (navigation must be a link, not a button). */
export function LinkButton({ href, variant, size, icon, className, children }: { href: string; variant?: Variant; size?: Size; icon?: ReactNode; className?: string; children: ReactNode }) {
    return (
        <Link href={href} className={buttonClass(variant, size, className)}>
            {icon}
            {children}
        </Link>
    );
}

export interface IconButtonProps extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'children'> {
    /** Accessible name, also the tooltip: icon-only controls must be labelled. */
    label: string;
    icon: ReactNode;
}

/** Round icon-only button. */
export const IconButton = forwardRef<HTMLButtonElement, IconButtonProps>(function IconButton({ label, icon, className, type = 'button', ...rest }, ref) {
    return (
        <button
            ref={ref}
            type={type}
            aria-label={label}
            title={label}
            className={cn('relative grid size-9 shrink-0 place-items-center rounded-full text-ink-2 transition hover:bg-hover hover:text-ink active:scale-[0.94] disabled:pointer-events-none disabled:opacity-45', className)}
            {...rest}
        >
            {icon}
        </button>
    );
});
