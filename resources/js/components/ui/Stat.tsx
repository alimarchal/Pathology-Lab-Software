import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowDownRight, ArrowUpRight } from 'lucide-react';
import { cn } from '@/lib/cn';
import type { Tone } from './Badge';

interface StatProps {
    label: string;
    value: ReactNode;
    /** "+12%" / "-3%": the sign decides the arrow, `deltaGood` the colour (more revenue is good, more critical results is not). */
    delta?: string;
    deltaGood?: boolean;
    hint?: ReactNode;
    icon?: ReactNode;
    tone?: Tone;
    href?: string;
}

const iconTone: Record<Tone, string> = {
    neutral: 'bg-active text-ink-2',
    accent: 'bg-accent-soft text-accent',
    success: 'bg-success-soft text-success',
    warning: 'bg-warning-soft text-warning',
    danger: 'bg-danger-soft text-danger',
    info: 'bg-info-soft text-info',
};

/** KPI tile. With `href` the whole tile opens the list behind the number. */
export function Stat({ label, value, delta, deltaGood, hint, icon, tone = 'accent', href }: StatProps) {
    const up = delta ? !delta.trim().startsWith('-') : false;
    const body = (
        <>
            <div className="flex items-start justify-between gap-3">
                <p className="text-[13px] font-medium text-ink-3">{label}</p>
                {icon ? <span className={cn('grid size-8 shrink-0 place-items-center rounded-full', iconTone[tone])}>{icon}</span> : null}
            </div>
            <p className="mt-1 text-[24px] leading-tight font-semibold tracking-tight text-ink tabular-nums">{value}</p>
            {delta || hint ? (
                <p className="mt-1 flex flex-wrap items-center gap-1.5 text-[12px] text-ink-3">
                    {delta ? (
                        <span className={cn('inline-flex items-center gap-0.5 font-semibold', (deltaGood ?? up) ? 'text-success' : 'text-danger')}>
                            {up ? <ArrowUpRight className="size-3.5" aria-hidden /> : <ArrowDownRight className="size-3.5" aria-hidden />}
                            <span className="ltr-iso">{delta}</span>
                        </span>
                    ) : null}
                    {hint}
                </p>
            ) : null}
        </>
    );
    const cls = 'block min-w-0 rounded-2xl bg-surface px-4 py-3.5 shadow-sm';
    return href ? <Link href={href} className={cn(cls, 'transition hover:shadow-md')}>{body}</Link> : <div className={cls}>{body}</div>;
}
