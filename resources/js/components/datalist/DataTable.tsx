import { useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { ArrowDown, ArrowUp, ChevronsUpDown } from 'lucide-react';
import { Skeleton } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import { RowActions } from '@/components/datalist/RowActions';
import type { DataListColumn, RowAction } from '@/components/datalist/types';
import type { Density } from '@/components/datalist/prefs';

const SHOW: Record<NonNullable<DataListColumn<unknown>['show']>, string> = { always: '', lg: 'max-lg:hidden', xl: 'max-xl:hidden' };

interface Props<T> {
    title: string;
    columns: ReadonlyArray<DataListColumn<T>>;
    rows: ReadonlyArray<T>;
    rowKey: (row: T) => string;
    sort: string | null;
    onSort: (sortKey: string) => void;
    onActivate?: (row: T) => void;
    rowActions?: (row: T) => RowAction[];
    density: Density;
    loading: boolean;
    condensed: boolean;
    /** footer row (totals) */
    footer?: ReactNode;
}

/** Desktop / tablet table: sticky header inside a scroll region, sortable headers, roving-tabindex keyboard navigation. */
export function DataTable<T>({ title, columns, rows, rowKey, sort, onSort, onActivate, rowActions, density, loading, condensed }: Props<T>) {
    const { t } = useI18n();
    const [focusIdx, setFocusIdx] = useState(0);
    const body = useRef<HTMLTableSectionElement>(null);

    const focusRow = (i: number) => {
        const list = body.current?.querySelectorAll<HTMLElement>('tr[data-row]');
        const target = list?.[Math.max(0, Math.min(i, (list?.length ?? 1) - 1))];
        target?.focus();
    };

    const onKey = (e: KeyboardEvent<HTMLTableRowElement>, i: number, row: T) => {
        if (e.target !== e.currentTarget) return; // let inner buttons/links handle their own keys
        switch (e.key) {
            case 'ArrowDown': e.preventDefault(); focusRow(i + 1); break;
            case 'ArrowUp': e.preventDefault(); focusRow(i - 1); break;
            case 'Home': e.preventDefault(); focusRow(0); break;
            case 'End': e.preventDefault(); focusRow(rows.length - 1); break;
            case 'PageDown': e.preventDefault(); focusRow(i + 8); break;
            case 'PageUp': e.preventDefault(); focusRow(i - 8); break;
            case 'Enter':
            case ' ':
                if (onActivate) {
                    e.preventDefault();
                    onActivate(row);
                }
                break;
        }
    };

    const pad = condensed ? 'px-2.5 2xl:px-3' : 'px-2.5 xl:px-3 2xl:px-4';
    const rowH = density === 'compact' ? 'h-8 text-[12px]' : condensed ? 'h-10 text-[13px]' : 'h-11 text-[13px]';
    const dir = sort?.startsWith('-') ? 'desc' : 'asc';
    const sortName = sort?.replace(/^-/, '') ?? null;

    return (
        <div
            role="region"
            aria-label={title}
            aria-busy={loading}
            tabIndex={rows.length === 0 ? 0 : -1}
            className="max-h-[calc(100dvh-15rem)] min-h-40 overflow-auto"
        >
            <table className="w-full border-separate border-spacing-0">
                <caption className="sr-only">{title}</caption>
                <thead>
                    <tr>
                        {columns.map((c) => {
                            const sorted = c.sortKey !== undefined && sortName === c.sortKey;
                            return (
                                <th
                                    key={c.key}
                                    scope="col"
                                    aria-sort={sorted ? (dir === 'asc' ? 'ascending' : 'descending') : c.sortKey ? 'none' : undefined}
                                    className={cn(
                                        'glass sticky top-0 z-10 border-b border-line py-2.5 text-xs font-medium tracking-wide whitespace-nowrap text-ink-3 first:ps-4 last:pe-4 xl:first:ps-6 xl:last:pe-6',
                                        pad,
                                        c.align === 'end' ? 'text-end' : 'text-start',
                                        SHOW[c.show ?? 'always'],
                                    )}
                                >
                                    {c.sortKey ? (
                                        <button
                                            type="button"
                                            onClick={() => onSort(c.sortKey as string)}
                                            className={cn('inline-flex items-center gap-1 rounded-md py-0.5 hover:text-ink', c.align === 'end' && 'flex-row-reverse', sorted && 'text-ink')}
                                            aria-label={`${c.header}: ${t('list.sort')}`}
                                        >
                                            {c.header}
                                            {sorted ? (dir === 'asc' ? <ArrowUp className="size-3" aria-hidden /> : <ArrowDown className="size-3" aria-hidden />) : <ChevronsUpDown className="size-3 opacity-50" aria-hidden />}
                                        </button>
                                    ) : (
                                        c.header
                                    )}
                                </th>
                            );
                        })}
                        {rowActions ? <th scope="col" className="glass sticky top-0 z-10 w-12 border-b border-line pe-4"><span className="sr-only">{t('list.rowActions')}</span></th> : null}
                    </tr>
                </thead>
                <tbody ref={body} className={cn(loading && rows.length > 0 && 'opacity-60 transition-opacity')}>
                    {loading && rows.length === 0
                        ? Array.from({ length: 6 }, (_, i) => (
                              <tr key={`sk-${i}`} aria-hidden>
                                  {columns.map((c) => (
                                      <td key={c.key} className={cn('border-b border-line', pad, rowH, SHOW[c.show ?? 'always'])}>
                                          <Skeleton className="h-3.5 w-3/4" />
                                      </td>
                                  ))}
                              </tr>
                          ))
                        : rows.map((row, i) => (
                              <tr
                                  key={rowKey(row)}
                                  data-row
                                  tabIndex={i === Math.min(focusIdx, rows.length - 1) ? 0 : -1}
                                  onFocus={() => setFocusIdx(i)}
                                  onKeyDown={(e) => onKey(e, i, row)}
                                  onClick={onActivate ? () => onActivate(row) : undefined}
                                  className={cn('group outline-none focus-visible:[&>td]:bg-accent-soft', onActivate && 'cursor-pointer')}
                              >
                                  {columns.map((c) => (
                                      <td
                                          key={c.key}
                                          className={cn(
                                              'border-b border-line text-ink group-hover:bg-hover first:ps-4 last:pe-4 xl:first:ps-6 xl:last:pe-6',
                                              pad,
                                              rowH,
                                              c.align === 'end' && 'text-end whitespace-nowrap tabular-nums',
                                              SHOW[c.show ?? 'always'],
                                          )}
                                      >
                                          {c.cell(row)}
                                      </td>
                                  ))}
                                  {rowActions ? (
                                      <td className="border-b border-line pe-4 text-end group-hover:bg-hover" onClick={(e) => e.stopPropagation()}>
                                          <RowActions actions={rowActions(row)} />
                                      </td>
                                  ) : null}
                              </tr>
                          ))}
                </tbody>
            </table>
        </div>
    );
}
