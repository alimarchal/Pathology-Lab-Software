import type { ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';

export function EmptyState({ icon: Icon, title, description, action }: { icon: LucideIcon; title: string; description?: string; action?: ReactNode }) {
    return (
        <div className="flex flex-col items-center justify-center gap-3 px-6 py-16 text-center">
            <div className="grid size-14 place-items-center rounded-2xl bg-active text-ink-3">
                <Icon className="size-6" strokeWidth={1.5} />
            </div>
            <div>
                <p className="text-[15px] font-semibold text-ink">{title}</p>
                {description ? <p className="mx-auto mt-1 max-w-sm text-[13px] text-ink-3">{description}</p> : null}
            </div>
            {action}
        </div>
    );
}
