import type { ReactNode } from 'react';
import { cn } from '@/lib/cn';

export interface Column<T> {
    key: string;
    header: string;
    align?: 'left' | 'right';
    className?: string;
    cell: (row: T) => ReactNode;
}

interface TableProps<T> {
    columns: ReadonlyArray<Column<T>>;
    rows: ReadonlyArray<T>;
    rowKey: (row: T) => string;
    onRowClick?: (row: T) => void;
    maxHeight?: string;
    caption?: string;
}

/** Simple dense table with a sticky header. For server-driven lists use <DataList> (components/datalist). */
export function Table<T>({ columns, rows, rowKey, onRowClick, maxHeight, caption }: TableProps<T>) {
    return (
        <div role="region" aria-label={caption ?? 'Table'} tabIndex={0} className="overflow-auto" style={maxHeight ? { maxHeight } : undefined}>
            <table className="w-full border-separate border-spacing-0 text-[13px]">
                {caption ? <caption className="sr-only">{caption}</caption> : null}
                <thead>
                    <tr>
                        {columns.map((c) => (
                            <th
                                key={c.key}
                                scope="col"
                                className={cn(
                                    'glass sticky top-0 z-10 border-b border-line px-4 py-2.5 text-xs font-medium tracking-wide text-ink-3 first:ps-6 last:pe-6',
                                    c.align === 'right' ? 'text-end' : 'text-start',
                                )}
                            >
                                {c.header}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={rowKey(row)} onClick={onRowClick ? () => onRowClick(row) : undefined} className={cn('group', onRowClick && 'cursor-pointer')}>
                            {columns.map((c) => (
                                <td
                                    key={c.key}
                                    className={cn(
                                        'h-11 border-b border-line px-4 text-ink group-last:border-b-0 first:ps-6 last:pe-6 group-hover:bg-hover',
                                        c.align === 'right' && 'text-end tabular-nums',
                                        c.className,
                                    )}
                                >
                                    {c.cell(row)}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
