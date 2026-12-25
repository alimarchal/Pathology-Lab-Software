import { useState } from 'react';
import { CalendarRange, Lock, LockOpen, Send, ShieldCheck, XCircle } from 'lucide-react';
import { BooksPage, ErrorBox, PeriodPill, SkeletonBlock } from '@/components/books/kit';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Card, EmptyState, LinkButton, Tabs, controlClass, useToast, SelectBox } from '@/components/ui';
import { ACC, useApi, useBooksCan, type Paged, type Period, type PeriodRequest } from '@/lib/accounting';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

/** Accounting periods: open (posting allowed) > closed (reversible) > locked (final). Every change asks for confirmation. */
export default function Periods() {
    const { t } = useI18n();
    const can = useBooksCan();
    const toast = useToast();
    const confirm = useConfirm();
    const [status, setStatus] = useState('');
    const [year, setYear] = useState('');
    const { data, error, loading, reload } = useApi<Paged<Period>>(`${ACC}/periods`, { 'filter[status]': status, 'filter[year]': year, per_page: 60, sort: '-starts_on' });
    const asks = useApi<{ data: PeriodRequest[] }>(`${ACC}/period-requests`, {});
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const run = async (p: Pick<Period, 'id' | 'name'>, action: 'close' | 'reopen' | 'lock'): Promise<void> => {
        const r = await confirm({
            title: t(`acc.period.${action}Title` as MessageKey, { name: p.name }),
            description: t(`acc.period.${action}Hint` as MessageKey),
            confirmLabel: t(`acc.period.${action}` as MessageKey),
            danger: action === 'lock',
        });
        if (!r.confirmed) return;
        setBusy(p.id);
        setProblem(null);
        api.post(`${ACC}/periods/${p.id}/${action}`)
            .then(() => { toast.success(t(`acc.period.${action}Done` as MessageKey, { name: p.name })); reload(); asks.reload(); })
            .catch((e: unknown) => setProblem(e instanceof HttpError ? e.message : t('common.error')))
            .finally(() => setBusy(null));
    };

    const send = (id: string, url: string, body: Record<string, string>, done: string): void => {
        setBusy(id);
        setProblem(null);
        api.post(url, body)
            .then(() => { toast.success(done); asks.reload(); })
            .catch((e: unknown) => setProblem(e instanceof HttpError ? e.message : t('common.error')))
            .finally(() => setBusy(null));
    };

    const ask = async (p: Period): Promise<void> => {
        const r = await confirm({ title: t('acc.ask.title', { name: p.name }), description: t('acc.ask.hint'), confirmLabel: t('acc.ask.send'), reason: { label: t('acc.ask.reason'), required: true, minLength: 5 } });
        if (r.confirmed) send(p.id, `${ACC}/periods/${p.id}/requests`, { reason: r.reason }, t('acc.ask.sent'));
    };

    const decline = async (a: PeriodRequest): Promise<void> => {
        const r = await confirm({ title: t('acc.ask.declineTitle', { name: a.period }), description: a.reason, confirmLabel: t('acc.ask.decline'), reason: { label: t('acc.ask.note'), required: true } });
        if (r.confirmed) send(a.id, `${ACC}/period-requests/${a.id}/decline`, { note: r.reason }, t('acc.ask.declined'));
    };

    const rows = asks.data?.data ?? [];
    const waiting = new Set(rows.filter((a) => a.status === 'pending').map((a) => a.period_id));

    const years = [...new Set((data?.data ?? []).map((p) => p.starts_on.slice(0, 4)))].sort().reverse();

    return (
        <BooksPage
            title={t('acc.nav.periods')}
            crumbs={[{ label: t('acc.nav.periods') }]}
            actions={can.ledger_verify ? <LinkButton href="/books/periods/integrity" icon={<ShieldCheck className="size-4" aria-hidden />}>{t('acc.integrity.title')}</LinkButton> : null}
        >
            {problem ? <div className="mb-4"><FormAlert message={problem} /></div> : null}
            {can.periods_request ? <p className="mb-4 text-sm text-ink-3">{t('acc.ask.intro')}</p> : null}
            {asks.error ? <div className="mb-4"><ErrorBox error={asks.error} onRetry={asks.reload} /></div> : null}
            {rows.length > 0 ? (
                <Card className="mb-4">
                    <h2 className="border-b border-line px-4 py-3 text-[15px] font-semibold text-ink sm:px-5">{t('acc.ask.list')}</h2>
                    <ul data-testid="period-requests">
                        {rows.map((a) => (
                            <li key={a.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-line px-4 py-3 last:border-0 sm:px-5" data-request={a.status}>
                                <div className="min-w-0 flex-1 basis-64">
                                    <p className="text-[14px] font-medium text-ink"><bdi dir="ltr">{a.period}</bdi> · {a.branch}</p>
                                    <p className="text-sm break-words text-ink-2">{a.reason}</p>
                                    <p className="text-xs text-ink-3">{a.requested_by} · {formatDate(a.created_at, true)}</p>
                                    {a.status === 'declined' ? <p className="mt-1 text-sm break-words text-ink-2">{a.decided_by}: {a.decision_note}</p> : null}
                                    {a.status === 'opened' && a.period_status === 'open' ? <p className="mt-1 text-sm text-ink-2">{t(can.periods_manage ? 'acc.ask.closeAgain' : 'acc.ask.postNow')}</p> : null}
                                </div>
                                {a.status === 'pending' && can.periods_manage ? (
                                    <div className="flex gap-2">
                                        <Button size="sm" variant="ghost" loading={busy === a.id} onClick={() => void decline(a)}>{t('acc.ask.decline')}</Button>
                                        <Button size="sm" icon={<LockOpen className="size-4" aria-hidden />} loading={busy === a.period_id} onClick={() => void run({ id: a.period_id, name: a.period }, 'reopen')}>{t('acc.ask.open')}</Button>
                                    </div>
                                ) : <Badge tone={a.status === 'pending' ? 'warning' : a.status === 'opened' ? 'success' : 'neutral'} dot>{t(`acc.ask.status.${a.status}`)}</Badge>}
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}
            {error ? <ErrorBox error={error} onRetry={reload} /> : !data ? <Card><SkeletonBlock rows={6} /></Card> : (
                <Card className={loading ? 'opacity-70' : ''}>
                    <div className="no-print flex flex-wrap items-center gap-3 border-b border-line px-4 py-3 sm:px-5">
                        <div role="group" aria-label={t('acc.col.status')} className="max-w-full whitespace-nowrap"><Tabs<string> items={[{ key: '', label: t('acc.all') }, ...(['open', 'closed', 'locked'] as const).map((s) => ({ key: s, label: t(`acc.status.${s}`) }))]} value={status} onChange={setStatus} /></div>
                        <div className="ms-auto"><SelectBox aria-label={t('acc.period.year')} value={year} onChange={(e) => setYear(e.target.value)} className={controlClass}>
                            <option value="">{t('acc.period.year')}: {t('acc.all')}</option>
                            {years.map((y) => <option key={y} value={y}>{y}</option>)}
                        </SelectBox></div>
                    </div>
                    {data.data.length === 0 ? <EmptyState icon={CalendarRange} title={t('acc.period.emptyTitle')} description={status || year ? undefined : t('acc.period.emptyHint')} /> : (
                    <div className="relative overflow-x-auto">
                        <table className="w-full min-w-[620px] text-[14px]" data-testid="periods-table">
                            <caption className="sr-only">{t('acc.nav.periods')}</caption>
                            <thead>
                                <tr className="border-b border-line text-xs tracking-wide text-ink-3">
                                    <th scope="col" className="px-5 py-2.5 text-start font-medium">{t('acc.col.period')}</th>
                                    <th scope="col" className="px-3 py-2.5 text-start font-medium">{t('acc.period.range')}</th>
                                    <th scope="col" className="px-3 py-2.5 text-start font-medium">{t('acc.col.status')}</th>
                                    <th scope="col" className="px-3 py-2.5 text-start font-medium max-lg:hidden">{t('acc.period.changed')}</th>
                                    <th scope="col" className="px-5 py-2.5 text-end font-medium"><span className="sr-only">{t('acc.col.actions')}</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {data.data.map((p) => (
                                    <tr key={p.id} className="border-b border-line last:border-0" data-period={p.name}>
                                        <td className="px-5 py-2.5 font-medium text-ink"><bdi dir="ltr">{p.name}</bdi></td>
                                        <td className="px-3 py-3 text-ink-2">{formatDate(p.starts_on)} – {formatDate(p.ends_on)}</td>
                                        <td className="px-3 py-3"><PeriodPill status={p.status} /></td>
                                        <td className="px-3 py-3 text-ink-3 max-lg:hidden">{p.locked_at ? t('acc.period.lockedAt', { date: formatDate(p.locked_at, true) }) : p.closed_at ? t('acc.period.closedAt', { date: formatDate(p.closed_at, true) }) : ''}</td>
                                        <td className="px-5 py-1.5 text-end">
                                            {can.periods_manage ? (
                                                <div className="flex justify-end gap-2">
                                                    {p.status === 'open' ? <Button size="sm" variant="ghost" icon={<XCircle className="size-4" aria-hidden />} loading={busy === p.id} onClick={() => void run(p, 'close')}>{t('acc.period.close')}</Button> : null}
                                                    {p.status === 'closed' ? <Button size="sm" variant="ghost" icon={<LockOpen className="size-4" aria-hidden />} loading={busy === p.id} onClick={() => void run(p, 'reopen')}>{t('acc.period.reopen')}</Button> : null}
                                                    {p.status === 'closed' ? <Button size="sm" variant="ghost" icon={<Lock className="size-4" aria-hidden />} loading={busy === p.id} onClick={() => void run(p, 'lock')}>{t('acc.period.lock')}</Button> : null}
                                                </div>
                                            ) : can.periods_request && p.status === 'closed' ? (
                                                waiting.has(p.id) ? <span className="text-sm text-ink-3">{t('acc.ask.status.pending')}</span>
                                                    : <Button size="sm" variant="ghost" icon={<Send className="size-4 rtl:-scale-x-100" aria-hidden />} loading={busy === p.id} onClick={() => void ask(p)}>{t('acc.ask.button')}</Button>
                                            ) : null}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    )}
                </Card>
            )}
        </BooksPage>
    );
}
