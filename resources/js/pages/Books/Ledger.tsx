import { useMemo } from 'react';
import { ChevronLeft, ChevronRight, ScrollText } from 'lucide-react';
import { BooksPage } from '@/components/books/kit';
import { ReportRunner, useUrlFilters } from '@/components/books/ReportRunner';
import { AsyncSelect, type AsyncOption } from '@/components/form';
import { Button, EmptyState, Tabs } from '@/components/ui';
import { ACC, accountName, useApi, useBranches, type Account } from '@/lib/accounting';
import { accountLoader } from '@/lib/accountingLoaders';
import { generalLedgerDoc, statementDoc, type GeneralLedgerData, type StatementData } from '@/lib/accountingReports';
import { useI18n } from '@/lib/i18n';

const PER_PAGE = 200;
const EXTRA_KEYS = ['account', 'mode', 'page'] as const;

/** General ledger (all accounts with activity) and account statement (one account, running balance). Opened from any report row. */
export default function Ledger() {
    const { t } = useI18n();
    const branches = useBranches();
    const filters = useUrlFilters(EXTRA_KEYS);
    const { values: v, set } = filters;
    const mode: 'statement' | 'gl' = v.mode === 'gl' ? 'gl' : 'statement';
    const accountId = v.account ?? '';
    const loader = useMemo(() => accountLoader(), []);
    const acct = useApi<{ data?: Account } & Partial<Account>>(accountId ? `${ACC}/accounts/${accountId}` : null);
    const account = acct.data ? (acct.data.data ?? (acct.data as Account)) : null;
    const value: AsyncOption | null = accountId ? { value: accountId, label: account ? `${account.code}  ${accountName(account)}` : '…' } : null;
    const page = Math.max(1, Number(v.page) || 1);
    const branchName = (id: string | undefined, code: string | undefined): string => (id ? (branches.find((b) => b.id === id)?.name ?? code ?? '') : (code ?? ''));

    const accountField = mode === 'statement' ? (
        <div className="sm:col-span-2">
            <AsyncSelect label={t('acc.led.account')} value={value} minChars={1} loader={loader} placeholder={t('acc.led.pick')} onChange={(o) => set({ account: o?.value ?? '', page: '' })} />
        </div>
    ) : null;

    const common = {
        filters,
        extraFields: accountField,
        extraChips: mode === 'statement' && accountId ? [{ key: 'account', label: t('acc.led.account'), value: account ? `${account.code} ${accountName(account)}` : '…' }] : [],
        onClearExtra: () => set({ account: '', page: '' }),
        mode: 'range' as const,
        toolbar: (
            <div className="no-print">
                <Tabs
                    items={[{ key: 'statement', label: t('acc.led.tabStatement') }, { key: 'gl', label: t('acc.led.tabGl') }]}
                    value={mode}
                    onChange={(k) => set({ mode: k === 'gl' ? 'gl' : '', page: '' })}
                />
            </div>
        ),
    };

    return (
        <BooksPage title={t('acc.nav.ledger')} subtitle={t('acc.led.intro')} crumbs={[{ label: t('acc.nav.ledger') }]}>
            {mode === 'statement' ? (
                <ReportRunner<StatementData>
                    key="statement"
                    {...common}
                    reportKey="account-statement"
                    title={account ? `${t('acc.rep.account-statement')}: ${account.code} ${accountName(account)}` : t('acc.rep.account-statement')}
                    fileBase={`statement-${account?.code ?? ''}`}
                    extra={{ account_id: accountId, per_page: PER_PAGE, page }}
                    blocked={accountId ? undefined : <EmptyState icon={ScrollText} title={t('acc.led.emptyTitle')} description={t('acc.led.emptyHint')} />}
                    build={(d, c) => statementDoc(d, c, branchName)}
                    footer={(d) => (d.total_lines > PER_PAGE ? (
                        <div className="no-print flex items-center justify-between gap-3 text-[13px] text-ink-3">
                            <span>{t('acc.led.paging', { from: (page - 1) * PER_PAGE + 1, to: Math.min(page * PER_PAGE, d.total_lines), total: d.total_lines })}</span>
                            <span className="flex gap-2">
                                <Button size="sm" icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} disabled={page <= 1} onClick={() => set({ page: String(page - 1) })}>{t('list.prev')}</Button>
                                <Button size="sm" icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} disabled={page * PER_PAGE >= d.total_lines} onClick={() => set({ page: String(page + 1) })}>{t('list.next')}</Button>
                            </span>
                        </div>
                    ) : null)}
                />
            ) : (
                <ReportRunner<GeneralLedgerData>
                    key="gl"
                    {...common}
                    reportKey="general-ledger"
                    title={t('acc.rep.general-ledger')}
                    fileBase="general-ledger"
                    extra={{ per_account: 300 }}
                    build={(d, c) => generalLedgerDoc(d, c, branchName)}
                    flags={{ department: true }}
                />
            )}
        </BooksPage>
    );
}
