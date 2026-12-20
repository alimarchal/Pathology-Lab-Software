import { useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { Copy, Pencil, RotateCcw, Send, Trash2 } from 'lucide-react';
import { Amount, BooksPage, ErrorBox, SkeletonBlock, StatusPill } from '@/components/books/kit';
import { DateField, FormAlert, useApiForm, useConfirm } from '@/components/form';
import { PrintFooter, PrintHeader } from '@/components/print';
import { PrintButton } from '@/components/print/PrintButton';
import { Badge, Button, Card, CardHeader, Sheet, Textarea, useToast } from '@/components/ui';
import { ACC, cents, fromCents, today, useApi, useBooksCan, useBranches, type JournalEntry } from '@/lib/accounting';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

/** One voucher: header, lines, the audit trail (hash chain position) and the actions that are allowed in its state. */
export default function JournalShow({ entryId }: { entryId: string }) {
    const { t } = useI18n();
    const can = useBooksCan();
    const toast = useToast();
    const confirm = useConfirm();
    const branches = useBranches();
    const { data, error, loading, reload } = useApi<{ data: JournalEntry }>(`${ACC}/journal-entries/${entryId}`, { include: 'lines,lines.account' });
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [reversing, setReversing] = useState(false);
    const e = data?.data;

    const act = (p: Promise<unknown>, ok: string): void => {
        setBusy(true);
        setProblem(null);
        p.then(() => { toast.success(ok); reload(); }).catch((x: unknown) => setProblem(x instanceof HttpError ? x.message : t('common.error'))).finally(() => setBusy(false));
    };

    const del = async (): Promise<void> => {
        const r = await confirm({ title: t('acc.journal.deleteTitle'), description: t('acc.journal.deleteHint'), danger: true, confirmLabel: t('acc.journal.delete') });
        if (!r.confirmed) return;
        setBusy(true);
        api.delete(`${ACC}/journal-entries/${entryId}`).then(() => { toast.success(t('acc.journal.deleted')); router.visit('/books/journal'); }).catch((x: unknown) => { setProblem(x instanceof HttpError ? x.message : t('common.error')); setBusy(false); });
    };
    const post = async (): Promise<void> => {
        const r = await confirm({ title: t('acc.journal.postTitle'), description: t('acc.journal.postHint'), confirmLabel: t('acc.journal.post') });
        if (r.confirmed) act(api.post(`${ACC}/journal-entries/${entryId}/post`), t('acc.journal.posted'));
    };

    if (error) return <BooksPage title={t('acc.nav.journal')} crumbs={[{ label: t('acc.nav.journal'), href: '/books/journal' }]}><ErrorBox error={error} onRetry={reload} /></BooksPage>;
    if (!e) return <BooksPage title={t('acc.nav.journal')} crumbs={[{ label: t('acc.nav.journal'), href: '/books/journal' }]}><Card><SkeletonBlock rows={7} /></Card></BooksPage>;

    const lines = e.lines ?? [];
    const dr = lines.reduce((s, l) => s + cents(l.debit), 0);
    const cr = lines.reduce((s, l) => s + cents(l.credit), 0);
    const title = e.voucher_number ?? t('acc.journal.draftEntry');
    const reversible = e.status === 'posted' && e.entry_kind === 'manual' && !e.reversed_by_id && !e.reversal_of_id && can.journal_reverse;
    const branch = branches.find((b) => b.id === e.branch_id)?.name ?? '';
    const source = e.source_type ? `${e.source_type}${e.source_event ? ` · ${e.source_event}` : ''}` : null;

    const actions = (
        <>
            {e.status === 'draft' && can.journal_create ? <Link href={`/books/journal/${e.id}/edit`}><Button icon={<Pencil className="size-4" aria-hidden />}>{t('acc.journal.edit')}</Button></Link> : null}
            {e.status === 'draft' && can.journal_post ? <Button variant="primary" icon={<Send className="size-4" aria-hidden />} loading={busy} onClick={() => void post()} data-testid="post-entry">{t('acc.journal.post')}</Button> : null}
            {e.status === 'draft' && can.journal_create ? <Button variant="danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => void del()}>{t('acc.journal.delete')}</Button> : null}
            {reversible ? <Button icon={<RotateCcw className="size-4" aria-hidden />} onClick={() => setReversing(true)} data-testid="reverse-entry">{t('acc.journal.reverse')}</Button> : null}
            <PrintButton title={`${title} - ${t('acc.journal.voucher')}`} />
        </>
    );

    return (
        <BooksPage title={title} subtitle={e.description ?? undefined} crumbs={[{ label: t('acc.nav.journal'), href: '/books/journal' }, { label: title }]} actions={actions}>
            <PrintHeader title={`${t('acc.journal.voucher')} ${title}`} filters={[{ label: t('acc.col.date'), value: formatDate(e.entry_date) }, { label: t('acc.col.branch'), value: branch }]} />
            <div className={`flex flex-col gap-5 ${loading ? 'opacity-70' : ''}`}>
                <FormAlert message={problem} />
                {e.reversed_by_id ? <p role="status" className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('acc.journal.reversedNote')} <Link href={`/books/journal/${e.reversed_by_id}`} className="font-medium underline">{t('acc.journal.openReversal')}</Link></p> : null}
                {e.reversal_of_id ? <p role="status" className="rounded-xl bg-active px-4 py-3 text-[14px] text-ink-2">{t('acc.journal.reversalNote')} <Link href={`/books/journal/${e.reversal_of_id}`} className="font-medium text-accent underline">{t('acc.journal.openOriginal')}</Link></p> : null}

                <Card>
                    <dl className="grid grid-cols-2 gap-x-6 gap-y-4 p-6 md:grid-cols-4" data-testid="entry-head">
                        <Fact label={t('acc.col.status')}><span className="inline-flex gap-1.5"><StatusPill status={e.status} />{e.reversed_by_id ? <StatusPill status="reversed" /> : null}</span></Fact>
                        <Fact label={t('acc.col.date')}>{formatDate(e.entry_date)}</Fact>
                        <Fact label={t('acc.col.branch')}>{branch}</Fact>
                        <Fact label={t('acc.journal.kind')}><Badge tone={e.entry_kind === 'manual' ? 'accent' : 'neutral'}>{t(`acc.kind.${e.entry_kind}` as MessageKey)}</Badge></Fact>
                        <Fact label={t('acc.journal.voucherType')}>{e.voucher_type} - {t(`acc.voucher.${e.voucher_type}` as MessageKey)}</Fact>
                        <Fact label={t('acc.col.reference')}><bdi dir="ltr">{e.reference ?? '-'}</bdi></Fact>
                        <Fact label={t('acc.journal.source')}>{source ?? t('acc.journal.sourceManual')}</Fact>
                        <Fact label={t('acc.col.amount')}><Amount value={fromCents(dr)} strong /></Fact>
                    </dl>
                </Card>

                <Card>
                    <CardHeader title={t('acc.journal.lines')} />
                    <div className="relative overflow-x-auto">
                        <table className="print-table w-full min-w-[560px] text-[14px] print:min-w-0" data-testid="entry-lines">
                            <caption className="sr-only">{t('acc.journal.lines')}</caption>
                            <thead>
                                <tr className="border-y border-line text-[12px] tracking-wide text-ink-3 uppercase">
                                    <th scope="col" className="w-10 px-5 py-2.5 text-start font-semibold">#</th>
                                    <th scope="col" className="px-3 py-2.5 text-start font-semibold">{t('acc.col.account')}</th>
                                    <th scope="col" className="px-3 py-2.5 text-start font-semibold max-md:hidden print:!table-cell">{t('acc.col.description')}</th>
                                    <th scope="col" className="num px-3 py-2.5 text-end font-semibold">{t('acc.col.debit')}</th>
                                    <th scope="col" className="num px-5 py-2.5 text-end font-semibold">{t('acc.col.credit')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {lines.map((l) => (
                                    <tr key={l.id} className="border-b border-line">
                                        <td className="px-5 py-2.5 text-ink-3">{l.line_no}</td>
                                        <td className="px-3 py-2.5">
                                            {l.account ? <Link href={`/books/ledger?account=${l.account.id}`} className="hover:text-accent print:text-black"><bdi dir="ltr" className="font-mono text-[13px] text-ink-3">{l.account.code}</bdi> {l.account.name}</Link> : '-'}
                                        </td>
                                        <td className="px-3 py-2.5 text-ink-2 max-md:hidden print:!table-cell">{l.description}</td>
                                        <td className="num px-3 py-2.5 text-end">{cents(l.debit) ? <Amount value={l.debit} /> : null}</td>
                                        <td className="num px-5 py-2.5 text-end">{cents(l.credit) ? <Amount value={l.credit} /> : null}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr className="font-semibold">
                                    <td className="px-5 py-3" colSpan={3}>{t('acc.total')}</td>
                                    <td className="num px-3 py-3 text-end"><Amount value={fromCents(dr)} /></td>
                                    <td className="num px-5 py-3 text-end"><Amount value={fromCents(cr)} /></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </Card>

                <Card className="no-print">
                    <CardHeader title={t('acc.journal.audit')} description={t('acc.journal.auditHint')} />
                    <dl className="grid grid-cols-1 gap-x-6 gap-y-4 px-6 pb-6 md:grid-cols-3" data-testid="entry-audit">
                        <Fact label={t('acc.journal.chainSeq')}>{e.chain_seq !== null ? <bdi dir="ltr">#{e.chain_seq}</bdi> : t('acc.journal.notChained')}</Fact>
                        <Fact label={t('acc.journal.postedAt')}>{e.posted_at ? formatDate(e.posted_at, true) : '-'}</Fact>
                        <div className="md:col-span-3">
                            <dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('acc.journal.hash')}</dt>
                            <dd className="mt-1 flex flex-wrap items-center gap-2">
                                {e.entry_hash ? (
                                    <>
                                        <code dir="ltr" className="break-all rounded-lg bg-active px-2.5 py-1.5 font-mono text-[12px] text-ink">{e.entry_hash}</code>
                                        <Button size="sm" variant="ghost" icon={<Copy className="size-3.5" aria-hidden />} onClick={() => { void navigator.clipboard?.writeText(e.entry_hash ?? ''); toast.success(t('acc.copied')); }}>{t('acc.copy')}</Button>
                                    </>
                                ) : <span className="text-[14px] text-ink-3">{t('acc.journal.hashDraft')}</span>}
                            </dd>
                        </div>
                    </dl>
                </Card>
            </div>
            {reversing ? <ReverseSheet entry={e} onClose={() => setReversing(false)} onDone={(id) => { setReversing(false); toast.success(t('acc.journal.reversed')); router.visit(`/books/journal/${id}`); }} /> : null}
            <PrintFooter />
        </BooksPage>
    );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div>
            <dt className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{label}</dt>
            <dd className="mt-1 text-[15px] text-ink">{children}</dd>
        </div>
    );
}

function ReverseSheet({ entry, onClose, onDone }: { entry: JournalEntry; onClose: () => void; onDone: (reversalId: string) => void }) {
    const { t } = useI18n();
    const f = useApiForm({ reason: '', date: today() });
    const submit = (): void => {
        f.submit<{ data: JournalEntry }>('POST', `${ACC}/journal-entries/${entry.id}/reverse`).then((r) => onDone(r.data.id)).catch(() => undefined);
    };
    return (
        <Sheet open onClose={onClose} placement="center" title={t('acc.journal.reverseTitle', { no: entry.voucher_number ?? '' })} description={t('acc.journal.reverseHint')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="danger" type="submit" form="reverse-form" loading={f.processing} data-testid="reverse-confirm">{t('acc.journal.reverse')}</Button></>}>
            <form id="reverse-form" noValidate onSubmit={(ev) => { ev.preventDefault(); submit(); }} className="flex flex-col gap-4">
                <FormAlert message={f.formError} />
                <Textarea label={t('acc.journal.reason')} required data-autofocus value={f.data.reason} error={f.errors.reason} onChange={(ev) => f.set('reason', ev.target.value)} />
                <DateField label={t('acc.journal.reverseDate')} hint={t('acc.journal.reverseDateHint')} value={f.data.date} error={f.errors.date} onChange={(v) => f.set('date', v)} />
            </form>
        </Sheet>
    );
}
