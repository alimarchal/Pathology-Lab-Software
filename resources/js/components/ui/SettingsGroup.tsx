import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';
import { Card } from './Card';

/** A group of settings: heading above, one rounded card with divided rows, optional explanation below. */
export function SettingsGroup({ title, description, actions, footer, children, className, id }: {
    title?: ReactNode; description?: ReactNode; actions?: ReactNode; footer?: ReactNode; children: ReactNode; className?: string; id?: string;
}) {
    return (
        <section id={id} className={cn('flex min-w-0 scroll-mt-20 flex-col gap-2', className)}>
            {title ? (
                <header className="flex items-end gap-3 px-1">
                    <div className="min-w-0 flex-1">
                        <h2 className="text-[15px] font-semibold text-ink">{title}</h2>
                        {description ? <p className="mt-0.5 text-[13px] text-ink-3">{description}</p> : null}
                    </div>
                    {actions}
                </header>
            ) : null}
            <Card className="divide-y divide-line">{children}</Card>
            {footer ? <p className="px-1 text-[12px] text-ink-3">{footer}</p> : null}
        </section>
    );
}

/** One setting: label and help at the start, control at the end. `inline` keeps a switch beside the text on phones; `stacked` puts the control below; `id` lets the settings search land on the row. */
export function SettingRow({ label, help, error, children, stacked, inline, id }: {
    label: ReactNode; help?: ReactNode; error?: string; children: ReactNode; stacked?: boolean; inline?: boolean; id?: string;
}) {
    return (
        <div id={id} className={cn('grid gap-x-6 gap-y-2.5 px-4 py-3 transition-colors duration-500 data-[found]:bg-accent-soft sm:px-5', inline ? 'grid-cols-[minmax(0,1fr)_auto] items-center' : !stacked && 'sm:grid-cols-[minmax(0,1fr)_minmax(9rem,15rem)] sm:items-center')}>
            <div className="min-w-0">
                <p className="text-[14px] font-medium text-ink">{label}</p>
                {help ? <p className="mt-0.5 text-[12.5px] text-ink-3">{help}</p> : null}
            </div>
            <div className="min-w-0">{children}</div>
            {error ? <p role="alert" className="col-span-full text-[12px] text-danger">{error}</p> : null}
        </div>
    );
}
