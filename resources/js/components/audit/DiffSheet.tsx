import { useEffect, useState } from 'react';
import { Badge, Sheet, Skeleton } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n } from '@/lib/i18n';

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

const show = (v: unknown): string => (v === null || v === undefined ? '' : typeof v === 'string' ? v : JSON.stringify(v));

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

    return (
        <Sheet open={row !== null} onClose={onClose} title={t('pt.audit.detail')} description={row ? `${row.type_label} · ${row.action}` : undefined} placement="right">
            {row ? (
                <div className="flex flex-col gap-4" data-testid="audit-detail">
                    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5 text-[13px]">
                        <dt className="text-ink-3">{t('pt.audit.when')}</dt><dd className="text-ink">{formatDate(row.at, true)}</dd>
                        <dt className="text-ink-3">{t('pt.audit.who')}</dt><dd className="text-ink">{row.user_name ?? t('pt.audit.system')}{row.by_platform ? <> <Badge tone="accent">{t('pt.audit.platform')}</Badge></> : null}</dd>
                        <dt className="text-ink-3">{t('pt.audit.branch')}</dt><dd className="text-ink">{row.branch_name ?? '—'}</dd>
                        <dt className="text-ink-3">{t('pt.audit.entity')}</dt><dd className="ltr-iso break-all text-ink">{row.type_label} · {row.entity_id}</dd>
                        {row.ip ? <><dt className="text-ink-3">IP</dt><dd className="ltr-iso text-ink">{row.ip}</dd></> : null}
                        {row.request_id ? <><dt className="text-ink-3">{t('pt.audit.request')}</dt><dd className="ltr-iso break-all text-ink">{row.request_id}</dd></> : null}
                    </dl>
                    {error ? <p role="alert" className="rounded-xl bg-danger-soft px-3 py-2 text-[13px] text-danger">{error}</p> : !detail ? (
                        <div className="flex flex-col gap-2"><Skeleton className="h-8 w-full" /><Skeleton className="h-8 w-full" /><Skeleton className="h-8 w-full" /></div>
                    ) : detail.diff.length === 0 ? (
                        <p className="text-[14px] text-ink-3">{t('pt.audit.noChanges')}</p>
                    ) : (
                        <div className="overflow-x-auto rounded-xl shadow-[0_0_0_1px_var(--border)]">
                            <table className="w-full min-w-[420px] border-collapse text-[13px]">
                                <caption className="sr-only">{t('pt.audit.detail')}</caption>
                                <thead>
                                    <tr className="border-b border-line text-[11px] tracking-wide text-ink-3 uppercase">
                                        <th scope="col" className="px-3 py-2 text-start font-semibold">{t('pt.audit.field')}</th>
                                        <th scope="col" className="px-3 py-2 text-start font-semibold">{t('pt.audit.before')}</th>
                                        <th scope="col" className="px-3 py-2 text-start font-semibold">{t('pt.audit.after')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {detail.diff.map((d) => (
                                        <tr key={d.field} className="border-b border-line last:border-0 align-top" data-testid="diff-row">
                                            <th scope="row" className="ltr-iso px-3 py-2 text-start font-medium break-all text-ink">{d.field}</th>
                                            <td className="px-3 py-2 break-words text-danger"><bdi>{d.kind === 'added' ? '' : <span className={d.masked ? 'text-ink-3 italic' : 'line-through decoration-danger/50'}>{show(d.old)}</span>}</bdi></td>
                                            <td className="px-3 py-2 break-words text-success"><bdi className={d.masked ? 'text-ink-3 italic' : undefined}>{d.kind === 'removed' ? '' : show(d.new)}</bdi></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="text-[12px] text-ink-3">{t('pt.audit.maskNote')}</p>
                </div>
            ) : null}
        </Sheet>
    );
}
