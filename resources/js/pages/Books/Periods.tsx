import { useState } from 'react';
import { CalendarRange, Lock, LockOpen, ShieldCheck, XCircle } from 'lucide-react';
import { BooksPage, ErrorBox, PeriodPill, SkeletonBlock } from '@/components/books/kit';
import { FormAlert, useConfirm } from '@/components/form';
import { Button, Card, EmptyState, LinkButton, Tabs, controlClass, useToast, SelectBox } from '@/components/ui';
import { ACC, useApi, useBooksCan, type Paged, type Period } from '@/lib/accounting';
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
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const run = async (p: Period, action: 'close' | 'reopen' | 'lock'): Promise<void> => {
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
            .then(() => { toast.success(t(`acc.period.${action}Done` as MessageKey, { name: p.name })); reload(); })
            .catch((e: unknown) => setProblem(e instanceof HttpError ? e.message : t('common.error')))
            .finally(() => setBusy(null));
    };

    const years = [...new Set((data?.data ?? []).map((p) => p.starts_on.slice(0, 4)))].sort().reverse();

    return (
        <BooksPage
            title={t('acc.nav.periods')}
            crumbs={[{ label: t('acc.nav.periods') }]}
            actions={can.ledger_verify ? <LinkButton href="/books/periods/integrity" icon={<ShieldCheck className="size-4" aria-hidden />}>{t('acc.integrity.title')}</LinkButton> : null}
        >
            {problem ? <div className="mb-4"><FormAlert message={problem} /></div> : null}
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
