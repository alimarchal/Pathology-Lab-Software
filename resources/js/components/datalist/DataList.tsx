import { useEffect, useId, useMemo, useRef, useState, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { AlertCircle, ListFilter, Rows3, Rows4, SearchX, Search, X } from 'lucide-react';
import { Button, Card, EmptyState, IconButton, Sheet, Tabs } from '@/components/ui';
import { PrintButton } from '@/components/print/PrintButton';
import type { TablePdfRequest } from '@/components/print/usePrint';
import type { AsyncOption } from '@/components/form/AsyncSelect';
import { useViewport } from '@/hooks/useMediaQuery';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import type { PageMeta } from '@/types/shared';
import { ColumnChooser } from '@/components/datalist/ColumnChooser';
import { DataCards } from '@/components/datalist/DataCards';
import { DataTable } from '@/components/datalist/DataTable';
import { FilterFields, type Draft, type LabelMap } from '@/components/datalist/FilterFields';
import { Pagination } from '@/components/datalist/Pagination';
import { PrintTable, cellText } from '@/components/datalist/PrintTable';
import { useColumnPrefs, useDensity, useLabelCache } from '@/components/datalist/prefs';
import { describeFilters } from '@/components/datalist/queryString';
import { ViewsMenu } from '@/components/datalist/ViewsMenu';
import { useSavedViews, type SavedViewStore } from '@/components/datalist/views';
import type { DataListColumn, FilterDef, ListController, RowAction } from '@/components/datalist/types';

export interface DataListProps<T> {
    /** Stable id: namespaces localStorage (saved views, column choice, labels). e.g. "orders". */
    id: string;
    /** Table caption + printed title. */
    title: string;
    list: ListController;
    columns: ReadonlyArray<DataListColumn<T>>;
    rows: ReadonlyArray<T>;
    meta: PageMeta | null;
    rowKey: (row: T) => string;
    filters?: ReadonlyArray<FilterDef>;
    /** Key of a `text` filter shown as an always-visible quick search box (not hidden in the panel). */
    searchKey?: string;
    searchPlaceholder?: string;
    /** Key of a `select` filter also shown as an always-visible segmented choice (All | Active | ...). Use it for the ONE filter people switch all day. */
    quickKey?: string;
    /** Row navigation: Inertia visit (also used by the phone card). */
    rowHref?: (row: T) => string;
    onRowClick?: (row: T) => void;
    /** "..." menu per row (edit, print, delete). Hide entries the user may not use with `hidden`. */
    rowActions?: (row: T) => RowAction[];
    error?: string | null;
    /** Extra toolbar buttons (Export, New ...). */
    toolbar?: ReactNode;
    emptyTitle?: string;
    emptyDescription?: string;
    emptyAction?: ReactNode;
    /** Server-side saved views (default: localStorage). */
    viewStore?: SavedViewStore;
    /** Disable the "PDF (exact A4)" entry. */
    noServerPdf?: boolean;
}

/**
 * Server-driven list screen kit for Spatie QueryBuilder endpoints.
 *  - state lives in the URL (filter[...], sort, page, per_page) via the `list` controller (useInertiaList / useFetchList)
 *  - filters: hidden by default; "Filters" button with active count; removable chips; "Clear all"; bottom sheet on phones
 *  - saved views, column chooser, density, sticky header, keyboard navigation (arrows / Home / End / Enter)
 *  - desktop table, tablet condensed table, phone cards; loading / empty / error states
 *  - printing: PrintButton (browser A4 + server PDF) and a print-only table with repeating headers
 */
export function DataList<T>({
    id, title, list, columns, rows, meta, rowKey, filters = [], searchKey, searchPlaceholder, quickKey, rowHref, onRowClick, rowActions, error, toolbar,
    emptyTitle, emptyDescription, emptyAction, viewStore, noServerPdf,
}: DataListProps<T>) {
    const { t } = useI18n();
    const viewport = useViewport();
    const panelId = useId();
    const [open, setOpen] = useState(false);
    const [draft, setDraft] = useState<Draft>(list.query.filters);
    const [labels, setLabels] = useState<LabelMap>({});
    const [density, setDensity] = useDensity();
    const cols = useColumnPrefs(id, columns);
    const cache = useLabelCache(id);
    const savedViews = useSavedViews(id, viewStore);

    const quick = useMemo(() => { const f = filters.find((x) => x.key === quickKey); return f?.type === 'select' ? f : undefined; }, [filters, quickKey]);
    const defs = useMemo(() => filters.filter((f) => f.key !== searchKey && f.key !== quick?.key), [filters, searchKey, quick]);
    const active = useMemo(() => describeFilters(list.query, filters, cache.get, t('common.yes')), [list.query, filters, cache, t]);
    // the search box and the segmented choice already show their value, so they get no chip and no count
    const panelActive = active.filter((a) => !(a.keys.length === 1 && (a.keys[0] === searchKey || (quick && a.keys[0] === quick.key && quick.options.some((o) => o.value === list.query.filters[quick.key])))));
    const phone = viewport === 'phone';

    // keep the draft in sync with the applied query whenever the panel opens or the URL changes under us
    useEffect(() => setDraft(list.query.filters), [list.query.filters]);

    const apply = () => {
        for (const def of defs) {
            if (def.type === 'async' && draft[def.key] && labels[def.key]) cache.put(def.key, draft[def.key] ?? '', labels[def.key]?.label ?? '');
        }
        list.setFilters(draft);
        setOpen(false);
    };

    const onLabel = (defKey: string, option: AsyncOption | null) => setLabels((l) => {
        const next = { ...l };
        if (option) next[defKey] = option;
        else delete next[defKey];
        return next;
    });

    const activate = rowHref ? (row: T) => router.visit(rowHref(row)) : onRowClick;
    // every click turns the order round; "no order" is not a step, a list always has one and going back to it looked like a dead click
    const onSort = (key: string) => list.setSort(list.query.sort === key ? `-${key}` : key);

    // quick search (debounced)
    const [q, setQ] = useState(searchKey ? (list.query.filters[searchKey] ?? '') : '');
    const lastApplied = useRef(q);
    useEffect(() => {
        if (!searchKey) return;
        const external = list.query.filters[searchKey] ?? '';
        if (external !== lastApplied.current) {
            lastApplied.current = external;
            setQ(external);
        }
    }, [list.query.filters, searchKey]);
    useEffect(() => {
        if (!searchKey || q === lastApplied.current) return;
        const timer = window.setTimeout(() => {
            lastApplied.current = q;
            const next = { ...list.query.filters };
            if (q === '') delete next[searchKey];
            else next[searchKey] = q;
            list.setFilters(next);
        }, 400);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    const printSpec = (): TablePdfRequest => {
        const keyed = cols.visible.map((c, i) => ({ c, k: `c${i}` }));
        return {
            title,
            filters: Object.fromEntries(active.map((a) => [a.label, a.value])),
            columns: keyed.map(({ c, k }) => ({ key: k, label: c.header, align: c.align === 'end' ? 'right' : 'left', width: c.printWidth })),
            rows: rows.slice(0, 5000).map((r) => Object.fromEntries(keyed.map(({ c, k }) => [k, cellText(c, r)]))),
        };
    };

    const filterContent = (
        <div className="flex flex-col gap-4">
            <FilterFields defs={defs} draft={draft} onChange={setDraft} labels={labels} onLabel={onLabel} idPrefix={`${id}-f`} />
            <div className="flex items-center justify-between gap-2 border-t border-line pt-4">
                <Button
                    variant="ghost"
                    onClick={() => {
                        setDraft({});
                        setLabels({});
                        list.clearFilters();
                    }}
                    disabled={Object.keys(draft).length === 0 && panelActive.length === 0}
                >
                    {t('filters.clear')}
                </Button>
                <Button variant="primary" className="min-w-28" onClick={apply} data-testid="filters-apply">
                    {t('filters.apply')}
                </Button>
            </div>
        </div>
    );

    const hasData = rows.length > 0;
    const showEmpty = !error && !list.loading && !hasData;

    return (
        <Card className="overflow-hidden">
            <div className="no-print flex flex-col gap-3 px-4 py-4 sm:px-6">
                <div className="flex flex-wrap items-center gap-2">
                    {searchKey ? (
                        <div className="relative min-w-0 flex-1 basis-56 sm:max-w-md">
                            <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                            <input
                                type="search"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                placeholder={searchPlaceholder ?? t('list.search')}
                                aria-label={searchPlaceholder ?? t('list.search')}
                                className="h-9 w-full rounded-[10px] bg-active ps-9 pe-3 text-sm text-ink placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]"
                            />
                        </div>
                    ) : null}
                    {quick ? (
                        <div className={cn('order-last w-full overflow-x-auto', quick.options.length <= 4 && 'xl:order-none xl:w-auto')} data-testid="quick-filter">
                            <Tabs
                                items={[{ key: '', label: t('list.all') }, ...quick.options.map((o) => ({ key: o.value, label: o.label }))]}
                                value={list.query.filters[quick.key] ?? ''}
                                onChange={(value) => {
                                    const next = { ...list.query.filters };
                                    if (value === '') delete next[quick.key];
                                    else next[quick.key] = value;
                                    list.setFilters(next);
                                }}
                            />
                        </div>
                    ) : null}
                    {defs.length > 0 ? (
                        <Button
                            onClick={() => setOpen((o) => !o)}
                            aria-expanded={open}
                            aria-controls={phone ? undefined : panelId}
                            icon={<ListFilter className="size-4" aria-hidden />}
                            className={panelActive.length > 0 ? '!bg-accent-soft !text-accent' : undefined}
                            data-testid="filters-toggle"
                        >
                            {t('filters.button')}
                            {panelActive.length > 0 ? (
                                <span className="ms-0.5 grid min-w-5 place-items-center rounded-full bg-accent-solid px-1.5 text-[11px] leading-5 font-semibold text-white" data-testid="filters-count">
                                    {panelActive.length}
                                </span>
                            ) : null}
                        </Button>
                    ) : null}
                    <div className="ms-auto flex items-center gap-2">
                        <ViewsMenu
                            views={savedViews.views}
                            canSave
                            onApply={(v) => list.apply(v.query)}
                            onSave={(name) => savedViews.save(name, { filters: list.query.filters, sort: list.query.sort, perPage: list.query.perPage })}
                            onRemove={savedViews.remove}
                        />
                        <ColumnChooser columns={columns} hidden={cols.hidden} onToggle={cols.toggle} onReset={cols.reset} />
                        {phone ? null : (
                            <IconButton
                                onClick={() => setDensity(density === 'compact' ? 'comfortable' : 'compact')}
                                aria-pressed={density === 'compact'}
                                label={t('list.density')}
                                icon={density === 'compact' ? <Rows4 className="size-4" aria-hidden /> : <Rows3 className="size-4" aria-hidden />}
                                className="size-9 bg-surface text-ink shadow-sm"
                            />
                        )}
                        <PrintButton scoped title={title} columns={cols.visible.length} serverPdf={noServerPdf ? undefined : printSpec} iconOnly />
                        {toolbar}
                    </div>
                </div>

                {defs.length > 0 && !phone ? (
                    <section id={panelId} hidden={!open} aria-label={t('filters.panel')} className="anim-pop rounded-2xl bg-surface-2 p-4 sm:p-5" data-testid="filters-panel">
                        {open ? filterContent : null}
                    </section>
                ) : null}

                {panelActive.length > 0 ? (
                    <div className="flex flex-wrap items-center gap-2" role="group" aria-label={t('filters.active')} data-testid="chips">
                        {panelActive.map((a) => (
                            <span key={a.keys.join('|')} className="inline-flex max-w-full items-center gap-1 rounded-full bg-accent-soft py-1 ps-3 pe-1 text-[13px] font-medium text-accent">
                                <span className="truncate">{a.label}: {a.value}</span>
                                <button
                                    type="button"
                                    onClick={() => list.removeKeys(a.keys)}
                                    aria-label={t('filters.remove', { name: a.label })}
                                    className="grid size-5 shrink-0 place-items-center rounded-full hover:bg-accent/15"
                                >
                                    <X className="size-3" aria-hidden />
                                </button>
                            </span>
                        ))}
                        <button type="button" onClick={() => list.clearFilters()} className="rounded-md px-1.5 text-[12px] font-semibold text-ink-2 underline-offset-2 hover:underline">
                            {t('filters.clear')}
                        </button>
                    </div>
                ) : null}
            </div>

            {phone && defs.length > 0 ? (
                <Sheet open={open} onClose={() => setOpen(false)} placement="bottom" title={t('filters.button')}>
                    {filterContent}
                </Sheet>
            ) : null}

            <div className="no-print border-t border-line" data-testid="list-body" data-viewport={viewport}>
                {error ? (
                    <div role="alert" className="flex flex-col items-center gap-3 px-6 py-14 text-center">
                        <AlertCircle className="size-8 text-danger" aria-hidden />
                        <p className="text-[15px] font-semibold text-ink">{t('list.errorTitle')}</p>
                        <p className="max-w-sm text-[13px] text-ink-3">{error}</p>
                        <Button onClick={list.reload}>{t('common.retry')}</Button>
                    </div>
                ) : showEmpty ? (
                    <EmptyState
                        icon={active.length > 0 ? SearchX : Rows3}
                        title={panelActive.length > 0 || !!(searchKey && list.query.filters[searchKey]) ? t('list.emptyFiltered') : (emptyTitle ?? t('list.empty'))}
                        description={active.length > 0 ? t('list.emptyFilteredHint') : emptyDescription}
                        action={active.length > 0 ? <Button onClick={() => list.clearFilters()}>{t('filters.clear')}</Button> : emptyAction}
                    />
                ) : phone ? (
                    <DataCards title={title} columns={cols.visible} rows={rows} rowKey={rowKey} rowHref={rowHref} onActivate={activate} rowActions={rowActions} loading={list.loading} />
                ) : (
                    <DataTable
                        title={title}
                        columns={cols.visible}
                        rows={rows}
                        rowKey={rowKey}
                        sort={list.query.sort}
                        onSort={onSort}
                        onActivate={activate}
                        rowActions={rowActions}
                        density={density}
                        loading={list.loading}
                        condensed={viewport === 'tablet'}
                    />
                )}
            </div>

            {meta && !error && meta.total > 0 ? <Pagination meta={meta} onPage={list.setPage} onPerPage={list.setPerPage} disabled={list.loading} /> : null}

            <PrintTable title={title} columns={cols.visible} rows={rows} rowKey={rowKey} filters={active} />
            <span className="sr-only" aria-live="polite">{list.loading ? t('common.loading') : ''}</span>
        </Card>
    );
}
