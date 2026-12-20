import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowDownRight, ArrowRight, ArrowUpRight, Minus, type LucideIcon } from 'lucide-react';
import { Skeleton } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

/** Every dashboard card is a bordered rounded-xl surface. When it has somewhere to go it is one whole link with a hover lift and a focus ring. */
const SURFACE = 'group relative flex h-full flex-col rounded-xl border border-line bg-surface p-4 shadow-[0_1px_2px_rgb(0_0_0/0.04)]';
const LIFT = 'transition hover:-translate-y-px hover:border-line-strong hover:shadow-md focus-visible:outline-none';

function CardShell({ href, className, title, children }: { href?: string; className?: string; title?: string; children: ReactNode }) {
    if (href) return <Link href={href} title={title} className={cn(SURFACE, LIFT, className)}>{children}</Link>;
    return <div title={title} className={cn(SURFACE, className)}>{children}</div>;
}

export interface Delta { value: number | null; good: 'up' | 'down' }

/** Key figure with period-over-period change. `value === null` while loading draws a skeleton of the same height, so nothing jumps. */
export function StatCard({ label, value, icon: Icon, delta, href, loading, spark }: { label: string; value: string | null; icon: LucideIcon; delta?: Delta; href?: string; loading?: boolean; spark?: ReactNode }) {
    const { t } = useI18n();
    const d = delta?.value ?? null;
    const dir = d === null || d === 0 ? 0 : d > 0 ? 1 : -1;
    const positive = dir === 0 || !delta ? null : (dir > 0) === (delta.good === 'up');
    const DeltaIcon = dir > 0 ? ArrowUpRight : dir < 0 ? ArrowDownRight : Minus;
    return (
        <CardShell href={href}>
            <div className="flex items-center justify-between gap-2">
                <p className="text-[13px] font-medium text-ink-2">{label}</p>
                <Icon className="size-4 shrink-0 text-ink-3" aria-hidden />
            </div>
            <div className="mt-2 min-h-8">{loading || value === null ? <Skeleton className="h-7 w-24" /> : <p className="text-[20px] leading-8 font-semibold tracking-tight whitespace-nowrap tabular-nums text-ink sm:text-[26px]">{value}</p>}</div>
            {delta ? (
                <p className={cn('mt-1 inline-flex flex-wrap items-center gap-x-1 text-[12px] tabular-nums', positive === null ? 'text-ink-3' : positive ? 'text-success' : 'text-danger')}>
                    <DeltaIcon className="size-3.5" aria-hidden />
                    {d === null ? t('ad.dash.noPrev') : `${d > 0 ? '+' : ''}${d}%`}
                    {d === null ? null : <span className="text-ink-3">{t('ad.dash.vsPrev')}</span>}
                </p>
            ) : null}
            {spark ? <div className="mt-2" aria-hidden>{spark}</div> : null}
            {href ? <ArrowRight className="absolute end-3 bottom-3 size-4 text-ink-3 opacity-0 transition group-hover:opacity-100 group-focus-visible:opacity-100 rtl:rotate-180" aria-hidden /> : null}
        </CardShell>
    );
}

/** A work queue: a count and a plain line on what it is. Zero shows a calm "all clear"; loading shows a skeleton. */
export function QueueCard({ label, hint, count, capped, icon: Icon, href, hot, loading, testId }: { label: string; hint: string; count: number | null; capped?: boolean; icon: LucideIcon; href: string; hot?: boolean; loading?: boolean; testId: string }) {
    const { t } = useI18n();
    const done = count === 0;
    return (
        <CardShell href={href}>
            <span className="sr-only" data-testid={testId} />
            <div className="flex items-start justify-between gap-2">
                <span className={cn('grid size-9 place-items-center rounded-lg', hot && !done ? 'bg-warning-soft text-warning' : 'bg-active text-ink-2')}><Icon className="size-[18px]" aria-hidden /></span>
                <ArrowRight className="size-4 text-ink-3 transition group-hover:translate-x-0.5 rtl:rotate-180 rtl:group-hover:-translate-x-0.5" aria-hidden />
            </div>
            <div className="mt-3 h-9">
                {loading || count === null ? <Skeleton className="h-8 w-16" /> : <p className="text-[30px] leading-9 font-semibold tracking-tight tabular-nums text-ink">{new Intl.NumberFormat().format(count)}{capped ? '+' : ''}</p>}
            </div>
            <p className="mt-1 text-[14px] font-medium text-ink">{label}</p>
            <p className="mt-0.5 text-[12px] text-ink-3">{done ? t('ui.dash.clear') : hint}</p>
        </CardShell>
    );
}

/** Compact attention tile (dues, low stock, QC ...). Highlights only when something is actually wrong. */
export function AttentionTile({ label, value, icon: Icon, href, hot, note }: { label: string; value: string; icon: LucideIcon; href?: string; hot?: boolean; note?: string }) {
    return (
        <CardShell href={href} title={note} className={cn('gap-1 p-3.5', hot && 'border-[var(--warning)]/30 bg-warning-soft')}>
            <span className="flex items-center gap-1.5 text-[13px] text-ink-2"><Icon className={cn('size-4', hot ? 'text-warning' : 'text-ink-3')} aria-hidden />{label}</span>
            <span className="text-[22px] leading-7 font-semibold tabular-nums text-ink">{value}</span>
            {note ? <span className="text-[12px] text-ink-3">{note}</span> : null}
        </CardShell>
    );
}

/** One quick action: icon + label, a single link. The primary one (New order) is filled. */
export function QuickAction({ label, icon: Icon, href, primary }: { label: string; icon: LucideIcon; href: string; primary?: boolean }) {
    return (
        <Link href={href} className={cn('inline-flex h-10 items-center gap-2 rounded-[10px] px-4 text-[14px] font-medium transition active:scale-[0.98] focus-visible:outline-none', primary ? 'bg-accent-solid text-white shadow-sm hover:brightness-110' : 'border border-line bg-surface text-ink shadow-[0_1px_2px_rgb(0_0_0/0.04)] hover:bg-hover')}>
            <Icon className="size-4" aria-hidden />{label}
        </Link>
    );
}

export function SectionHeading({ id, title, hint, right }: { id: string; title: string; hint?: string; right?: ReactNode }) {
    return (
        <div className="mb-3 flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 id={id} className="text-[15px] font-semibold tracking-tight text-ink">{title}</h2>
                {hint ? <p className="text-[13px] text-ink-3">{hint}</p> : null}
            </div>
            {right}
        </div>
    );
}
