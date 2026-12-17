import { useCallback, useMemo } from 'react';
import { Link } from '@inertiajs/react';
import { BookPlus } from 'lucide-react';
import { Amount, BooksPage, StatusPill } from '@/components/books/kit';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Button } from '@/components/ui';
import { ACC, cents, fromCents, useBooksCan, useBranches, type JournalEntry } from '@/lib/accounting';
import { accountLoader } from '@/lib/accountingLoaders';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

const KINDS = ['manual', 'auto', 'adjustment', 'reversal', 'opening'] as const;
const VOUCHERS = ['JV', 'SV', 'RV', 'PV', 'PU', 'SJ', 'CM', 'CV', 'OB'] as const;

export const entryTotal = (e: JournalEntry): string => fromCents((e.lines ?? []).reduce((s, l) => s + cents(l.debit), 0));

/** Every posting of the books: automatic (from billing, stock, payments) and manual. Hidden filters, saved views, print. */
export default function Journal() {
    const { t } = useI18n();
    const can = useBooksCan();
    const branches = useBranches();
    const defaults = useMemo(() => ({ sort: '-entry_date' }), []);
    const fetcher = useCallback((qs: string, signal: AbortSignal) => api.get<Record<string, unknown>>(`${ACC}/journal-entries?${qs}${qs ? '&' : ''}include=lines`, undefined, signal), []);
    const list = useFetchList<JournalEntry>(`${ACC}/journal-entries`, { defaults, fetcher });
    const branchName = (id: string): string => branches.find((b) => b.id === id)?.code ?? '';
    const accounts = useMemo(() => accountLoader(), []);

    const filters: FilterDef[] = [
        { key: 'voucher_number', type: 'text', label: t('acc.col.voucher'), placeholder: 'JV-…' },
        { key: 'date', type: 'dateRange', label: t('acc.col.date'), fromKey: 'from', toKey: 'to' },
        { key: 'status', type: 'select', label: t('acc.col.status'), options: (['draft', 'posted'] as const).map((s) => ({ value: s, label: t(`acc.status.${s}` as MessageKey) })) },
        { key: 'entry_kind', type: 'select', label: t('acc.journal.kind'), options: KINDS.map((k) => ({ value: k, label: t(`acc.kind.${k}` as MessageKey) })) },
        { key: 'branch_id', type: 'select', label: t('acc.col.branch'), options: branches.map((b) => ({ value: b.id, label: b.name })) },
        { key: 'voucher_type', type: 'select', label: t('acc.journal.voucherType'), options: VOUCHERS.map((v) => ({ value: v, label: `${v} - ${t(`acc.voucher.${v}` as MessageKey)}` })) },
        { key: 'account_id', type: 'async', label: t('acc.led.account'), loader: accounts },
        { key: 'reference', type: 'text', label: t('acc.col.reference') },
        { key: 'description', type: 'text', label: t('acc.col.description') },
    ];

    const columns: DataListColumn<JournalEntry>[] = [
        { key: 'date', header: t('acc.col.date'), sortKey: 'entry_date', required: true, card: 'subtitle', cell: (e) => <span className="whitespace-nowrap">{formatDate(e.entry_date)}</span>, value: (e) => formatDate(e.entry_date) },
        {
            key: 'voucher', header: t('acc.col.voucher'), sortKey: 'voucher_number', required: true, card: 'title',
            cell: (e) => <span className="ltr-iso font-medium whitespace-nowrap">{e.voucher_number ?? t('acc.journal.draftNo')}</span>, value: (e) => e.voucher_number ?? t('acc.status.draft'),
        },
        { key: 'desc', header: t('acc.col.description'), card: 'meta', cell: (e) => <span className="line-clamp-2">{e.description}</span>, value: (e) => e.description ?? '', printWidth: 3 },
        { key: 'branch', header: t('acc.col.branch'), show: 'lg', cell: (e) => branchName(e.branch_id), value: (e) => branchName(e.branch_id) },
        { key: 'kind', header: t('acc.journal.kind'), show: 'lg', card: 'hidden', cell: (e) => <Badge tone={e.entry_kind === 'manual' ? 'accent' : 'neutral'}>{t(`acc.kind.${e.entry_kind}` as MessageKey)}</Badge>, value: (e) => t(`acc.kind.${e.entry_kind}` as MessageKey) },
        { key: 'ref', header: t('acc.col.reference'), show: 'xl', defaultHidden: false, cell: (e) => <span className="ltr-iso whitespace-nowrap">{e.reference ?? ''}</span>, value: (e) => e.reference ?? '' },
        { key: 'amount', header: t('acc.col.amount'), align: 'end', cell: (e) => <Amount value={entryTotal(e)} />, value: (e) => entryTotal(e) },
        { key: 'status', header: t('acc.col.status'), card: 'badge', cell: (e) => <span className="inline-flex gap-1.5"><StatusPill status={e.status} />{e.reversed_by_id ? <StatusPill status="reversed" /> : null}</span>, value: (e) => t(`acc.status.${e.status}` as MessageKey) },
    ];

    return (
        <BooksPage title={t('acc.nav.journal')} subtitle={t('acc.journal.intro')} crumbs={[{ label: t('acc.nav.journal') }]}
            actions={can.journal_create ? <Link href="/books/journal/new"><Button variant="primary" icon={<BookPlus className="size-4" aria-hidden />} data-testid="new-entry">{t('acc.journal.new')}</Button></Link> : null}>
            <DataList<JournalEntry>
                id="acc-journal"
                title={t('acc.nav.journal')}
                list={list}
                rows={list.rows}
                meta={list.meta}
                error={list.error?.message ?? null}
                rowKey={(e) => e.id}
                rowHref={(e) => `/books/journal/${e.id}`}
                searchKey="voucher_number"
                searchPlaceholder={t('acc.journal.search')}
                filters={filters}
                columns={columns}
                emptyTitle={t('acc.journal.emptyTitle')}
                emptyDescription={t('acc.journal.emptyHint')}
            />
        </BooksPage>
    );
}
