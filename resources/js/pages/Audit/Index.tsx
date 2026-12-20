import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Download, RefreshCw, ScrollText } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DiffSheet, type AuditRow } from '@/components/audit/DiffSheet';
import { ErrorBox, FilterPanel, SkeletonBlock, type ActiveChip } from '@/components/books/kit';
import { DateField } from '@/components/form';
import { PrintFooter, PrintHeader } from '@/components/print';
import { PrintButton } from '@/components/print/PrintButton';
import { Badge, Button, Card, EmptyState, Input, Select, type Tone } from '@/components/ui';
import { api, buildUrl, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { DATE_PRESETS, matchPreset, presetDates, useUrlState, type DatePreset } from '@/lib/urlState';

interface Lookups {
    users: Array<{ id: string; name: string }>;
    branches: Array<{ id: string; name: string }>;
    types: Array<{ value: string; label: string }>;
    events: string[];
}

interface Page {
    data: AuditRow[];
    next_cursor: string | null;
}

const TONE: Record<string, Tone> = { created: 'success', updated: 'accent', deleted: 'danger', voided: 'danger', login_failed: 'warning', lockout: 'danger', exported: 'warning', viewed: 'neutral', restored: 'success' };

const DEFAULTS = { ...presetDates('last_7'), user_id: '', branch_id: '', type: '', event: '', q: '' };

export default function AuditIndex({ events, export_max }: { events: string[]; export_max: number }) {
    const { t } = useI18n();
    const { values: v, set, reset } = useUrlState(DEFAULTS);
    const [rows, setRows] = useState<AuditRow[]>([]);
    const [next, setNext] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [more, setMore] = useState(false);
    const [error, setError] = useState<HttpError | null>(null);
    const [lookups, setLookups] = useState<Lookups | null>(null);
    const [open, setOpen] = useState<AuditRow | null>(null);
    const [tick, setTick] = useState(0);
    const abort = useRef<AbortController | null>(null);

    const params = useMemo(() => ({ from: v.from, to: v.to, user_id: v.user_id, branch_id: v.branch_id, type: v.type, event: v.event, q: v.q.trim() }), [v]);

    useEffect(() => {
        api.get<{ data: Lookups }>('/audit/lookups').then((r) => setLookups(r.data)).catch(() => setLookups({ users: [], branches: [], types: [], events }));
    }, [events]);

    useEffect(() => {
        abort.current?.abort();
        const ac = new AbortController();
        abort.current = ac;
        setLoading(true);
        setError(null);
        api.get<Page>('/audit/data', params, ac.signal)
            .then((r) => {
                setRows(r.data);
                setNext(r.next_cursor);
                setLoading(false);
            })
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(e instanceof HttpError ? e : new HttpError(0, t('common.loadError')));
                setLoading(false);
            });
        return () => ac.abort();
    }, [params, tick, t]);

    const loadMore = useCallback(async (): Promise<void> => {
        if (!next) return;
        setMore(true);
        try {
            const r = await api.get<Page>('/audit/data', { ...params, cursor: next });
            setRows((cur) => [...cur, ...r.data]);
            setNext(r.next_cursor);
        } catch (e) {
            setError(e instanceof HttpError ? e : new HttpError(0, t('common.loadError')));
        } finally {
            setMore(false);
        }
    }, [next, params, t]);

    const preset = matchPreset(v.from, v.to);
    const chips: ActiveChip[] = [];
    if (v.from !== DEFAULTS.from || v.to !== DEFAULTS.to) chips.push({ key: 'range', label: t('pt.audit.period'), value: `${formatDate(v.from)} – ${formatDate(v.to)}` });
    if (v.user_id) chips.push({ key: 'user_id', label: t('pt.audit.who'), value: lookups?.users.find((u) => u.id === v.user_id)?.name ?? '…' });
    if (v.branch_id) chips.push({ key: 'branch_id', label: t('pt.audit.branch'), value: lookups?.branches.find((b) => b.id === v.branch_id)?.name ?? '…' });
    if (v.type) chips.push({ key: 'type', label: t('pt.audit.entityType'), value: lookups?.types.find((x) => x.value === v.type)?.label ?? v.type });
    if (v.event) chips.push({ key: 'event', label: t('pt.audit.action'), value: t(`pt.audit.ev.${v.event}` as MessageKey) });
    if (v.q.trim()) chips.push({ key: 'q', label: t('pt.audit.entityId'), value: v.q.trim() });

    const remove = (key: string): void => (key === 'range' ? reset(['from', 'to']) : reset([key as 'user_id']));
    const caption = `${formatDate(v.from)} – ${formatDate(v.to)}`;
    const csvHref = buildUrl('/audit/export', params);
    const title = t('pt.audit.title');
    const eventLabel = (e: string): string => t(`pt.audit.ev.${e}` as MessageKey);

    return (
        <AppLayout title={title} wide>
            <div className="mb-4">
                <h1 className="text-xl font-semibold text-ink">{title}</h1>
                <p className="max-w-3xl text-[14px] text-ink-2">{t('pt.audit.intro')}</p>
            </div>
            <FilterPanel
                chips={chips}
                onRemove={remove}
                onClear={() => reset()}
                caption={<>{t('acc.scope')}: <bdi>{caption}</bdi></>}
                actions={
                    <>
                        <Button icon={<RefreshCw className="size-4" aria-hidden />} onClick={() => setTick((n) => n + 1)} aria-label={t('acc.refresh')} title={t('acc.refresh')} />
                        <a href={csvHref} data-testid="audit-export" className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-4 text-sm font-medium text-ink shadow-sm hover:bg-hover" title={t('pt.audit.exportHint', { n: export_max })}>
                            <Download className="size-4" aria-hidden /><span className="max-sm:sr-only">{t('acc.exportCsv')}</span>
                        </a>
                        <PrintButton title={`${title} - ${caption}`} columns={6} />
                    </>
                }
            >
                <Select label={t('acc.filter.quick')} value={preset ?? 'custom'} onChange={(e) => { if (e.target.value !== 'custom') set(presetDates(e.target.value as DatePreset)); }} options={[...DATE_PRESETS.map((p) => ({ value: p, label: t(`mis.preset.${p}` as MessageKey) })), { value: 'custom', label: t('acc.preset.custom') }]} />
                <DateField label={t('acc.filter.from')} value={v.from} onChange={(x) => set({ from: x })} max={v.to} />
                <DateField label={t('acc.filter.to')} value={v.to} onChange={(x) => set({ to: x })} min={v.from} />
                <Select label={t('pt.audit.who')} value={v.user_id} onChange={(e) => set({ user_id: e.target.value })} options={[{ value: '', label: t('pt.audit.anyone') }, ...(lookups?.users ?? []).map((u) => ({ value: u.id, label: u.name }))]} />
                <Select label={t('pt.audit.branch')} value={v.branch_id} onChange={(e) => set({ branch_id: e.target.value })} options={[{ value: '', label: t('branch.all') }, ...(lookups?.branches ?? []).map((b) => ({ value: b.id, label: b.name }))]} />
                <Select label={t('pt.audit.entityType')} value={v.type} onChange={(e) => set({ type: e.target.value })} options={[{ value: '', label: t('pt.audit.anyType') }, ...(lookups?.types ?? []).map((x) => ({ value: x.value, label: x.label }))]} />
                <Select label={t('pt.audit.action')} value={v.event} onChange={(e) => set({ event: e.target.value })} options={[{ value: '', label: t('pt.audit.anyAction') }, ...events.map((e) => ({ value: e, label: eventLabel(e) }))]} />
                <Input label={t('pt.audit.entityId')} value={v.q} onChange={(e) => set({ q: e.target.value })} placeholder="0190a1b2-…" hint={t('pt.audit.entityIdHint')} data-testid="audit-q" className="[&_input]:ltr-iso" autoComplete="off" />
            </FilterPanel>

            <PrintHeader title={title} filters={[{ label: t('pt.audit.period'), value: caption }, ...chips.filter((c) => c.key !== 'range').map((c) => ({ label: c.label, value: c.value }))]} />

            {error ? (
                <ErrorBox error={error} onRetry={() => setTick((n) => n + 1)} />
            ) : loading ? (
                <Card><SkeletonBlock rows={8} /></Card>
            ) : rows.length === 0 ? (
                <Card><EmptyState icon={ScrollText} title={t('pt.audit.empty')} description={t('pt.audit.emptyHint')} /></Card>
            ) : (
                <div className="flex flex-col gap-3">
                    <div className="relative overflow-x-auto rounded-2xl bg-surface shadow-sm print:overflow-visible print:rounded-none print:shadow-none" data-testid="audit-table">
                        <table className="print-table w-full min-w-[760px] border-collapse text-[14px] print:min-w-0">
                            <caption className="sr-only">{`${title} · ${caption}`}</caption>
                            <thead>
                                <tr className="border-b border-line text-[12px] tracking-wide text-ink-3 uppercase">
                                    <th scope="col" className="px-4 py-3 text-start font-semibold whitespace-nowrap print:px-1.5">{t('pt.audit.when')}</th>
                                    <th scope="col" className="px-4 py-3 text-start font-semibold print:px-1.5">{t('pt.audit.who')}</th>
                                    <th scope="col" className="px-4 py-3 text-start font-semibold print:px-1.5">{t('pt.audit.action')}</th>
                                    <th scope="col" className="px-4 py-3 text-start font-semibold print:px-1.5">{t('pt.audit.entity')}</th>
                                    <th scope="col" className="px-4 py-3 text-start font-semibold print:px-1.5">{t('pt.audit.branch')}</th>
                                    <th scope="col" className="px-4 py-3 text-start font-semibold print:px-1.5">{t('pt.audit.changes')}</th>
                                    <th scope="col" className="no-print px-4 py-3"><span className="sr-only">{t('pt.audit.detail')}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.id} className="border-b border-line align-top last:border-0" data-testid="audit-row">
                                        <td className="px-4 py-2.5 whitespace-nowrap text-ink-2 print:px-1.5">{formatDate(r.at, true)}</td>
                                        <td className="px-4 py-2.5 text-ink print:px-1.5">{r.user_name ?? <span className="text-ink-3">{t('pt.audit.system')}</span>}{r.by_platform ? <span className="ms-1 text-[11px] text-accent">({t('pt.audit.platform')})</span> : null}</td>
                                        <td className="px-4 py-2.5 print:px-1.5"><Badge tone={TONE[r.event] ?? 'neutral'}>{r.event === 'custom' ? r.action : eventLabel(r.event)}</Badge></td>
                                        <td className="px-4 py-2.5 print:px-1.5"><span className="font-medium text-ink">{r.type_label}</span><span className="ltr-iso block text-[12px] text-ink-3">{r.entity_id.slice(0, 8)}…</span></td>
                                        <td className="px-4 py-2.5 text-ink-2 print:px-1.5">{r.branch_name ?? '—'}</td>
                                        <td className="px-4 py-2.5 text-[13px] text-ink-2 print:px-1.5"><bdi className="ltr-iso">{r.fields.join(', ')}</bdi></td>
                                        <td className="no-print px-4 py-2.5 text-end"><Button size="sm" onClick={() => setOpen(r)} aria-label={t('pt.audit.viewFor', { type: r.type_label })} data-testid="audit-view">{t('pt.audit.view')}</Button></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="no-print flex flex-wrap items-center justify-between gap-3">
                        <p className="text-[13px] text-ink-3" data-testid="audit-count">{t('pt.audit.shown', { n: rows.length })}</p>
                        {next ? <Button onClick={() => void loadMore()} loading={more} data-testid="audit-more">{t('pt.audit.older')}</Button> : <p className="text-[13px] text-ink-3">{t('pt.audit.end')}</p>}
                    </div>
                </div>
            )}
            <DiffSheet row={open} onClose={() => setOpen(null)} />
        <PrintFooter />
        </AppLayout>
    );
}
