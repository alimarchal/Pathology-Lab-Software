import type { HTMLAttributes, ReactNode } from 'react';
import { cn } from '@/lib/cn';

export function Card({ className, ...rest }: HTMLAttributes<HTMLDivElement>) {
    return <div className={cn('rounded-xl border border-line bg-surface shadow-[0_1px_2px_rgb(0_0_0/0.04)] print:break-inside-avoid print:rounded-none print:border-black print:shadow-none', className)} {...rest} />;
}

export function CardHeader({ title, description, action }: { title: string; description?: string; action?: ReactNode }) {
    return (
        <div className="flex items-center justify-between gap-4 px-6 pt-5 pb-4">
            <div>
                <h2 className="text-[17px] leading-6 font-semibold tracking-tight text-ink">{title}</h2>
                {description ? <p className="text-[13px] text-ink-3">{description}</p> : null}
            </div>
            {action}
        </div>
    );
}
