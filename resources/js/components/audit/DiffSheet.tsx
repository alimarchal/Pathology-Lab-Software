import { useEffect, useState, type ReactNode } from 'react';
import { Badge, Sheet, Skeleton } from '@/components/ui';
import { cn } from '@/lib/cn';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

export interface AuditRow {
    id: string;
    at: string;
    event: string;
    action: string;
    user_name: string | null;
    by_platform: boolean;
    branch_name: string | null;
    type_label: string;
    entity_id: string;
    ip: string | null;
    request_id: string | null;
    fields: string[];
    has_changes: boolean;
}

interface DiffLine {
    field: string;
    old: unknown;
    new: unknown;
    kind: 'added' | 'removed' | 'changed';
    masked: boolean;
}

interface Detail extends AuditRow {
    diff: DiffLine[];
}

/** `discount_limit_percent` -> "Discount limit percent". */
export const fieldLabel = (f: string): string => f.replace(/[_.]+/g, ' ').trim().replace(/^./, (c) => c.toLocaleUpperCase());

/** `JournalEntry`, `route_sheet` -> "Journal entry", "Route sheet". Labels the server already wrote in words stay as they are. */
export const typeName = (s: string): string => (/\s/.test(s) ? s : fieldLabel(s.replace(/([a-z])([A-Z])/g, (_, a: string, b: string) => `${a} ${b.toLowerCase()}`)));

const ISO_TIME = /^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/;

/** Before / after of one audit entry. Values arrive already masked by the server (passwords, tokens, encrypted blobs, personal data). */
export function DiffSheet({ row, onClose }: { row: AuditRow | null; onClose: () => void }) {
    const { t } = useI18n();
    const [detail, setDetail] = useState<Detail | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        setDetail(null);
        setError(null);
        if (!row) return;
        const ac = new AbortController();
        api.get<{ data: Detail }>(`/audit/entries/${row.id}`, undefined, ac.signal)
            .then((r) => setDetail(r.data))
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(e instanceof HttpError ? e.message : t('common.loadError'));
            });
        return () => ac.abort();
    }, [row, t]);

    const show = (v: unknown): string => {
        if (v === null || v === undefined || v === '') return '-';
        if (typeof v === 'boolean') return v ? t('common.yes') : t('ad.no');
        if (typeof v === 'string') return ISO_TIME.test(v) ? formatDate(/(Z|[+-]\d{2}(:?\d{2})?)$/.test(v) ? v : `${v.replace(' ', 'T')}Z`, true) : v; // stored times are UTC without a zone mark
        return Array.isArray(v) && v.every((x) => typeof x !== 'object') ? v.join(', ') : JSON.stringify(v);
    };
    const fact = (label: string, value: ReactNode) => <div className="flex gap-4 py-1.5"><dt className="w-24 shrink-0 text-ink-3">{label}</dt><dd className="min-w-0 break-words text-ink">{value}</dd></div>;

    return (
        <Sheet open={row !== null} onClose={onClose} title={t('pt.audit.detail')} description={row ? `${typeName(row.type_label)} · ${row.event === 'custom' ? fieldLabel(row.action) : t(`pt.audit.ev.${row.event}` as MessageKey)}` : undefined} placement="right">
            {row ? (
                <div className="flex flex-col gap-4" data-testid="audit-detail">
                    <dl className="text-[14px]">
                        {fact(t('pt.audit.when'), formatDate(row.at, true))}
                        {fact(t('pt.audit.who'), <>{row.user_name ?? t('pt.audit.system')}{row.by_platform ? <> <Badge tone="accent">{t('pt.audit.platform')}</Badge></> : null}</>)}
                        {row.branch_name ? fact(t('pt.audit.branch'), row.branch_name) : null}
                    </dl>
                    {error ? <p role="alert" className="rounded-xl bg-danger-soft px-3 py-2 text-[13px] text-danger">{error}</p> : !detail ? (
                        <div className="flex flex-col gap-2"><Skeleton className="h-8 w-full" /><Skeleton className="h-8 w-full" /><Skeleton className="h-8 w-full" /></div>
                    ) : detail.diff.length === 0 ? (
                        <p className="text-[14px] text-ink-3">{t('pt.audit.noChanges')}</p>
                    ) : (
                        <ul className="divide-y divide-line overflow-hidden rounded-xl ring-1 ring-line">
                            {detail.diff.map((d) => (
                                <li key={d.field} className="px-4 py-3 text-[14px]" data-testid="diff-row">
                                    <p className="font-medium text-ink" title={d.field}>{fieldLabel(d.field)}</p>
                                    <dl className="mt-1 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5">
                                        {d.kind === 'added' ? null : <><dt className="text-ink-3">{t('pt.audit.before')}</dt><dd className={cn('break-words', d.masked ? 'text-ink-3 italic' : 'text-ink-2')}><bdi>{show(d.old)}</bdi></dd></>}
                                        {d.kind === 'removed' ? null : <><dt className="text-ink-3">{t('pt.audit.after')}</dt><dd className={cn('break-words', d.masked ? 'text-ink-3 italic' : 'font-medium text-ink')}><bdi>{show(d.new)}</bdi></dd></>}
                                    </dl>
                                </li>
                            ))}
                        </ul>
                    )}
                    <details className="text-[12px] text-ink-3">
                        <summary className="cursor-pointer">{t('au.more')}</summary>
                        <dl className="mt-1">
                            {fact(t('pt.audit.entityId'), <span className="ltr-iso break-all">{row.entity_id}</span>)}
                            {row.ip ? fact('IP', <span className="ltr-iso">{row.ip}</span>) : null}
                            {row.request_id ? fact(t('pt.audit.request'), <span className="ltr-iso break-all">{row.request_id}</span>) : null}
                        </dl>
                        <p className="mt-2">{t('pt.audit.maskNote')}</p>
                    </details>
                </div>
            ) : null}
        </Sheet>
    );
}
