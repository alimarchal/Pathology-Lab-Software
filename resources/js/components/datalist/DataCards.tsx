import { Link } from '@inertiajs/react';
import { Skeleton } from '@/components/ui';
import { cn } from '@/lib/cn';
import { RowActions } from '@/components/datalist/RowActions';
import type { DataListColumn, RowAction } from '@/components/datalist/types';

interface Props<T> {
    title: string;
    columns: ReadonlyArray<DataListColumn<T>>;
    rows: ReadonlyArray<T>;
    rowKey: (row: T) => string;
    rowHref?: (row: T) => string;
    onActivate?: (row: T) => void;
    rowActions?: (row: T) => RowAction[];
    loading: boolean;
}

/** Phone layout: one card per row. Column `card` roles decide where each value lands. */
export function DataCards<T>({ title, columns, rows, rowKey, rowHref, onActivate, rowActions, loading }: Props<T>) {
    const role = (r: DataListColumn<T>['card']) => columns.filter((c) => (c.card ?? 'meta') === r);
    const titleCol = role('title')[0] ?? columns[0];
    const subtitle = role('subtitle')[0];
    const badge = role('badge')[0];
    const meta = columns.filter((c) => (c.card ?? 'meta') === 'meta' && c !== titleCol);

    if (loading && rows.length === 0) {
        return (
            <ul aria-hidden className="flex flex-col gap-2 p-3">
                {Array.from({ length: 4 }, (_, i) => (
                    <li key={i} className="rounded-xl p-4 shadow-sm"><Skeleton className="h-4 w-2/3" /><Skeleton className="mt-3 h-3 w-full" /></li>
                ))}
            </ul>
        );
    }

    return (
        <ul aria-label={title} aria-busy={loading} className={cn('flex flex-col gap-2 p-3', loading && 'opacity-60')}>
            {rows.map((row) => {
                const href = rowHref?.(row);
                const heading = titleCol?.cell(row);
                return (
                    <li key={rowKey(row)} className="relative rounded-xl bg-surface-2 p-4 ring-1 ring-line">
                        <div className="flex items-start justify-between gap-3">
                            <div className="min-w-0">
                                <p className="text-[15px] font-semibold break-words text-ink">
                                    {href ? (
                                        <Link href={href} className="after:absolute after:inset-0 after:content-['']">{heading}</Link>
                                    ) : onActivate ? (
                                        <button type="button" onClick={() => onActivate(row)} className="text-start after:absolute after:inset-0 after:content-['']">{heading}</button>
                                    ) : (
                                        heading
                                    )}
                                </p>
                                {subtitle ? <p className="mt-0.5 text-[13px] break-words text-ink-3">{subtitle.cell(row)}</p> : null}
                            </div>
                            {badge || rowActions ? (
                                <div className="flex shrink-0 items-center gap-1">
                                    {badge?.cell(row)}
                                    {rowActions ? <div className="relative z-10"><RowActions actions={rowActions(row)} /></div> : null}
                                </div>
                            ) : null}
                        </div>
                        {meta.length ? (
                            <dl className="mt-3 grid grid-cols-2 gap-x-3 gap-y-2 text-[13px]">
                                {meta.map((c) => (
                                    <div key={c.key} className="min-w-0">
                                        <dt className="text-[11px] text-ink-3">{c.header}</dt>
                                        <dd className="break-words text-ink">{c.cell(row)}</dd>
                                    </div>
                                ))}
                            </dl>
                        ) : null}
                    </li>
                );
            })}
        </ul>
    );
}
