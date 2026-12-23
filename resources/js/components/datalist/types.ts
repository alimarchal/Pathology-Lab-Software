import type { ReactNode } from 'react';
import type { AsyncLoader } from '@/components/form/AsyncSelect';

export interface FilterOption {
    value: string;
    label: string;
}

interface FilterBase {
    /** Unique id of the filter (also its Spatie key for single-key types). */
    key: string;
    label: string;
}

/** A filter field. Every type maps onto Spatie `filter[...]` keys that the endpoint allow-lists. */
export type FilterDef =
    | (FilterBase & { type: 'text'; placeholder?: string })
    | (FilterBase & { type: 'select'; options: ReadonlyArray<FilterOption> })
    /** Sent as `filter[key]=a,b,c` (Spatie array filter). */
    | (FilterBase & { type: 'multiselect'; options: ReadonlyArray<FilterOption> })
    /** Sent as `filter[fromKey]` and `filter[toKey]` (ISO dates). */
    | (FilterBase & { type: 'dateRange'; fromKey: string; toKey: string })
    | (FilterBase & { type: 'numberRange'; minKey: string; maxKey: string; step?: number; prefix?: string })
    /** Sent as `filter[key]=1` when on, removed when off. */
    | (FilterBase & { type: 'boolean'; trueLabel?: string })
    /** Typeahead against the server (patient / referrer / test ...). Sent as `filter[key]=<id>`. */
    | (FilterBase & { type: 'async'; loader: AsyncLoader; placeholder?: string });

export interface ListQuery {
    /** Spatie filter map, values already serialised ("a,b" for multi, "1" for boolean). */
    filters: Record<string, string>;
    /** Spatie sort expression: `name`, `-created_at`, or null for the endpoint default. */
    sort: string | null;
    page: number;
    perPage: number | null;
    /** `include=` relations. */
    include: string[];
}

export const EMPTY_QUERY: ListQuery = { filters: {}, sort: null, page: 1, perPage: null, include: [] };

/** One active filter as shown in chips, the print summary line and the server-PDF header. */
export interface ActiveFilter {
    /** keys removed from the query when the chip is dismissed */
    keys: string[];
    label: string;
    value: string;
}

export interface ListController {
    query: ListQuery;
    loading: boolean;
    /** Replace the whole filter map (resets to page 1). */
    setFilters: (filters: Record<string, string>) => void;
    removeKeys: (keys: string[]) => void;
    clearFilters: () => void;
    setSort: (sort: string | null) => void;
    setPage: (page: number) => void;
    setPerPage: (perPage: number) => void;
    /** Replace filters + sort + perPage at once (saved views). */
    apply: (q: Pick<ListQuery, 'filters' | 'sort' | 'perPage'>) => void;
    reload: () => void;
}

export interface DataListColumn<T> {
    key: string;
    header: string;
    cell: (row: T) => ReactNode;
    /** Spatie sort name; makes the header clickable. */
    sortKey?: string;
    align?: 'start' | 'end';
    /** Table breakpoint at which this column appears (tablet = condensed => `lg`/`xl` columns drop out). Default `always`. */
    show?: 'always' | 'lg' | 'xl';
    defaultHidden?: boolean;
    /** Cannot be hidden in the column chooser. */
    required?: boolean;
    /** Phone card role. `title` = card heading, `subtitle` under it, `badge` top-end, `meta` label/value row (default), `hidden` omitted. */
    card?: 'title' | 'subtitle' | 'badge' | 'meta' | 'hidden';
    /** Plain-text value for print and server PDF. Defaults to `cell(row)` when that is a string/number. */
    value?: (row: T) => string | number | null | undefined;
    /** Relative width weight for the server PDF (0.3 .. 10). */
    printWidth?: number;
}

/** One entry of a row's "..." menu. */
export interface RowAction {
    key: string;
    label: string;
    icon?: ReactNode;
    /** Inertia link ... */
    href?: string;
    /** ... or a handler. */
    onClick?: () => void;
    danger?: boolean;
    hidden?: boolean;
    disabled?: boolean;
}
