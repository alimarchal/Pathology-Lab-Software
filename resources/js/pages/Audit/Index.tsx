import { useCallback, useEffect, useMemo, useState } from 'react';
import { Download } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DiffSheet, fieldLabel, typeName, type AuditRow } from '@/components/audit/DiffSheet';
import { DataList, type DataListColumn, type FilterDef, type ListController } from '@/components/datalist';
import { Badge, Button, buttonClass, controlClass, type Tone, SelectBox } from '@/components/ui';
import { api, buildUrl, HttpError } from '@/lib/http';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { DATE_PRESETS, matchPreset, presetDates, useUrlState, type DatePreset } from '@/lib/urlState';

interface Lookups {
    users: Array<{ id: string; name: string }>;
    branches: Array<{ id: string; name: string }>;
    types: Array<{ value: string; label: string }>;
    events: string[];
}
interface Page { data: AuditRow[]; next_cursor: string | null }

const TONE: Record<string, Tone> = { created: 'success', updated: 'accent', deleted: 'danger', voided: 'danger', login_failed: 'warning', lockout: 'danger', exported: 'warning', viewed: 'neutral', restored: 'success' };
const KEYS = ['user_id', 'branch_id', 'type', 'event', 'q'] as const;
const DEFAULTS = { ...presetDates('last_7'), user_id: '', branch_id: '', type: '', event: '', q: '' };

/** Who did what, and when. The period is always set (last 7 days at first); a click on a row shows the values before and after. */
export default function AuditIndex({ events, export_max }: { events: string[]; export_max: number }) {
    const { t } = useI18n();
    const { values: v, set, reset } = useUrlState(DEFAULTS);
    const [rows, setRows] = useState<AuditRow[]>([]);
    const [next, setNext] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [more, setMore] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [lookups, setLookups] = useState<Lookups | null>(null);
    const [open, setOpen] = useState<AuditRow | null>(null);
    const [tick, setTick] = useState(0);

    const params = useMemo(() => ({ from: v.from, to: v.to, user_id: v.user_id, branch_id: v.branch_id, type: v.type, event: v.event, q: v.q.trim() }), [v]);
    const message = useCallback((e: unknown) => (e instanceof HttpError ? e.message : t('common.loadError')), [t]);

    useEffect(() => {
        api.get<{ data: Lookups }>('/audit/lookups').then((r) => setLookups(r.data)).catch(() => setLookups({ users: [], branches: [], types: [], events }));
    }, [events]);

    useEffect(() => {
        const ac = new AbortController();
        setLoading(true);
        setError(null);
        api.get<Page>('/audit/data', params, ac.signal)
            .then((r) => { setRows(r.data); setNext(r.next_cursor); setLoading(false); })
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(message(e));
                setLoading(false);
            });
        return () => ac.abort();
    }, [params, tick, message]);

    const loadMore = async (): Promise<void> => {
        if (!next) return;
        setMore(true);
        try {
            const r = await api.get<Page>('/audit/data', { ...params, cursor: next });
            setRows((cur) => [...cur, ...r.data]);
            setNext(r.next_cursor);
        } catch (e) { setError(message(e)); } finally { setMore(false); }
    };

    // The period select shows a preset; only a custom range appears as a filter chip.
    const preset = matchPreset(v.from, v.to);
    const list = useMemo<ListController>(() => {
        const active: Record<string, string> = Object.fromEntries(KEYS.filter((k) => v[k] !== '').map((k) => [k, v[k]]));
        if (!preset) Object.assign(active, { from: v.from, to: v.to });
        const setFilters = (f: Record<string, string>) => set({
            ...Object.fromEntries(KEYS.map((k) => [k, f[k] ?? ''])),
            ...(f.from || f.to ? { from: f.from || (f.to ?? v.from), to: f.to || DEFAULTS.to } : preset ? {} : { from: DEFAULTS.from, to: DEFAULTS.to }),
        });
        return {
            query: { filters: active, sort: null, page: 1, perPage: null, include: [] },
            loading, setFilters,
            removeKeys: (keys) => setFilters(Object.fromEntries(Object.entries(active).filter(([k]) => !keys.includes(k)))),
            clearFilters: () => reset(),
            setSort: () => undefined, setPage: () => undefined, setPerPage: () => undefined,
            apply: (q) => setFilters(q.filters),
            reload: () => setTick((n) => n + 1),
        };
    }, [v, preset, loading, set, reset]);

    const eventLabel = (e: string): string => t(`pt.audit.ev.${e}` as MessageKey);
    const action = (r: AuditRow) => (r.event === 'custom' ? fieldLabel(r.action) : eventLabel(r.event));
    const filters: FilterDef[] = [
        { key: 'q', type: 'text', label: t('pt.audit.entityId') },
        { key: 'user_id', type: 'select', label: t('pt.audit.who'), options: (lookups?.users ?? []).map((u) => ({ value: u.id, label: u.name })) },
        { key: 'branch_id', type: 'select', label: t('pt.audit.branch'), options: (lookups?.branches ?? []).map((b) => ({ value: b.id, label: b.name })) },
        { key: 'type', type: 'select', label: t('pt.audit.entityType'), options: (lookups?.types ?? []).map((x) => ({ value: x.value, label: typeName(x.label) })) },
        { key: 'event', type: 'select', label: t('pt.audit.action'), options: events.map((e) => ({ value: e, label: eventLabel(e) })) },
        { key: 'range', type: 'dateRange', label: t('pt.audit.period'), fromKey: 'from', toKey: 'to' },
    ];
    const typeLabel = (r: AuditRow) => typeName(r.type_label);
    const who = (r: AuditRow) => r.user_name ?? t('pt.audit.system');
    const columns: DataListColumn<AuditRow>[] = [
        { key: 'when', header: t('pt.audit.when'), card: 'subtitle', cell: (r) => <span className="whitespace-nowrap text-ink-2" data-testid="audit-row">{formatDate(r.at, true)}</span>, value: (r) => formatDate(r.at, true) },
        { key: 'who', header: t('pt.audit.who'), cell: (r) => <>{r.user_name ?? <span className="text-ink-3">{t('pt.audit.system')}</span>}{r.by_platform ? <span className="ms-1 text-[12px] text-accent">({t('pt.audit.platform')})</span> : null}</>, value: who },
        { key: 'action', header: t('pt.audit.action'), card: 'badge', cell: (r) => <Badge tone={TONE[r.event] ?? 'neutral'}>{action(r)}</Badge>, value: action },
        { key: 'record', header: t('pt.audit.entity'), required: true, card: 'title', cell: (r) => <span className="font-medium">{typeLabel(r)}</span>, value: typeLabel },
        { key: 'fields', header: t('pt.audit.changes'), show: 'lg', card: 'hidden', cell: (r) => <span className="line-clamp-1 text-ink-2" title={r.fields.map(fieldLabel).join(', ')}>{r.fields.map(fieldLabel).join(', ')}</span>, value: (r) => r.fields.map(fieldLabel).join(', ') },
        { key: 'branch', header: t('pt.audit.branch'), show: 'xl', card: 'hidden', cell: (r) => r.branch_name ?? '', value: (r) => r.branch_name ?? '' },
        { key: 'id', header: t('pt.audit.entityId'), defaultHidden: true, cell: (r) => <span className="ltr-iso text-[12px] text-ink-3">{r.entity_id}</span>, value: (r) => r.entity_id },
    ];
    const title = t('pt.audit.title');

    return (
        <SettingsLayout wide
            title={title}
            actions={
                <>
                    <SelectBox
                        aria-label={t('pt.audit.period')} className={cn(controlClass, '!h-9 !w-auto')} value={preset ?? 'custom'} data-testid="audit-period"
                        onChange={(e) => { if (e.target.value !== 'custom') set(presetDates(e.target.value as DatePreset)); }}
                    >
                        {DATE_PRESETS.map((p) => <option key={p} value={p}>{t(`mis.preset.${p}` as MessageKey)}</option>)}
                        {preset ? null : <option value="custom">{t('acc.preset.custom')}</option>}
                    </SelectBox>
                    <a href={buildUrl('/audit/export', params)} title={t('pt.audit.exportHint', { n: export_max })} className={buttonClass('secondary', 'md')} data-testid="audit-export"><Download className="size-4" aria-hidden />CSV</a>
                </>
            }
        >
            <div data-testid="audit-table">
                <DataList<AuditRow>
                    id="audit" title={`${title}: ${formatDate(v.from)} – ${formatDate(v.to)}`} list={list} rows={rows} meta={null} rowKey={(r) => r.id} filters={filters} columns={columns}
                    searchKey="q" searchPlaceholder={t('au.search')} onRowClick={setOpen} error={error} emptyTitle={t('pt.audit.empty')} emptyDescription={t('pt.audit.emptyHint')}
                />
            </div>
            {!loading && !error && rows.length > 0 ? (
                <div className="no-print mt-4 flex flex-wrap items-center justify-between gap-3 text-[13px] text-ink-3">
                    <p data-testid="audit-count">{t('pt.audit.shown', { n: rows.length })}</p>
                    {next ? <Button onClick={() => void loadMore()} loading={more} data-testid="audit-more">{t('pt.audit.older')}</Button> : null}
                </div>
            ) : null}
            <DiffSheet row={open} onClose={() => setOpen(null)} />
        </SettingsLayout>
    );
}
