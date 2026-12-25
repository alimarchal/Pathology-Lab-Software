import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { api, HttpError } from '@/lib/http';
import { getLocale } from '@/lib/i18n';
import type { BranchRef, SharedProps } from '@/types/shared';

/** JSON API root of the accounting module (routes/accounting.php). Pages live under /books. */
export const ACC = '/accounting';

export type AccType = 'ASSET' | 'LIABILITY' | 'EQUITY' | 'INCOME' | 'EXPENSE';

export interface Account {
    id: string;
    code: string;
    name: string;
    name_ur: string | null;
    parent_id: string | null;
    type: AccType | null;
    normal_balance: 'debit' | 'credit';
    is_group: boolean;
    is_contra: boolean;
    is_active: boolean;
    is_system: boolean;
    section: string | null;
    cash_flow: string | null;
    branch_id: string | null;
    department_id: string | null;
}

export interface JournalLine {
    id: string;
    line_no: number;
    account_id: string;
    account: { id: string; code: string; name: string } | null;
    branch_id: string | null;
    department_id: string | null;
    party_id: string | null;
    ref_type: string | null;
    ref_id: string | null;
    debit: string;
    credit: string;
    description: string | null;
}

export type EntryStatus = 'draft' | 'posted';
export type EntryKind = 'manual' | 'auto' | 'adjustment' | 'reversal' | 'opening';

export interface JournalEntry {
    id: string;
    branch_id: string;
    voucher_type: string;
    voucher_number: string | null;
    entry_date: string;
    status: EntryStatus;
    entry_kind: EntryKind;
    reference: string | null;
    description: string | null;
    source_type: string | null;
    source_id: string | null;
    source_event: string | null;
    reversal_of_id: string | null;
    reversed_by_id: string | null;
    chain_seq: number | null;
    entry_hash: string | null;
    posted_at: string | null;
    lines?: JournalLine[];
}

export interface Period {
    id: string;
    name: string;
    starts_on: string;
    ends_on: string;
    status: 'open' | 'closed' | 'locked';
    closed_at: string | null;
    locked_at: string | null;
}

/** A branch asked for a closed month to be opened for a late entry. */
export interface PeriodRequest {
    id: string;
    period_id: string;
    period: string;
    period_status: Period['status'];
    branch: string;
    reason: string;
    status: 'pending' | 'opened' | 'declined';
    requested_by: string | null;
    created_at: string;
    decided_by: string | null;
    decided_at: string | null;
    decision_note: string | null;
}

export interface Overview {
    enabled: boolean;
    currency: string;
    current_period: { id: string; name: string; starts_on: string; ends_on: string; status: Period['status'] };
    counts: { accounts: number; draft_entries: number; open_periods: number };
    ledger_head: { last_seq: number; last_hash: string; updated_at: string } | null;
    reports: Array<{ key: string; label: string; params: string[] }>;
    can: Record<string, boolean>;
}

export interface BankAccount {
    id: string;
    name: string;
    kind: 'bank' | 'cash' | 'card_clearing' | 'wallet';
    branch_id: string | null;
    bank_name: string | null;
    account_no_masked: string | null;
    is_default: boolean;
    is_active: boolean;
    account: { id: string; code: string; name: string } | null;
}

export interface Paged<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

export interface BooksCan {
    view: boolean;
    reports: boolean;
    journal_create: boolean;
    journal_post: boolean;
    journal_reverse: boolean;
    chart_manage: boolean;
    /** Holds the permission and works in every branch. */
    periods_manage: boolean;
    /** May ask the main accountant to open a closed month. */
    periods_request: boolean;
    banks_manage: boolean;
    payments_create: boolean;
    payments_void: boolean;
    ledger_verify: boolean;
}

/** `can` flags the server puts on every /books page. */
export function useBooksCan(): BooksCan {
    const props = usePage<{ can?: Partial<BooksCan> } & SharedProps>().props;
    const c = props.can ?? {};
    return {
        view: Boolean(c.view), reports: Boolean(c.reports), journal_create: Boolean(c.journal_create), journal_post: Boolean(c.journal_post), journal_reverse: Boolean(c.journal_reverse),
        chart_manage: Boolean(c.chart_manage), periods_manage: Boolean(c.periods_manage), periods_request: Boolean(c.periods_request), banks_manage: Boolean(c.banks_manage), payments_create: Boolean(c.payments_create), payments_void: Boolean(c.payments_void), ledger_verify: Boolean(c.ledger_verify),
    };
}

/** Branches the signed-in user may use. */
export function useBranches(): BranchRef[] {
    return usePage<SharedProps>().props.auth?.branch.available ?? [];
}

export function useCurrentBranchId(): string | null {
    return usePage<SharedProps>().props.auth?.branch.current?.id ?? null;
}

export interface ApiState<T> {
    data: T | null;
    error: HttpError | null;
    loading: boolean;
    reload: () => void;
}

type Query = Record<string, string | number | boolean | null | undefined | ReadonlyArray<string | number>>;

/** GET a JSON endpoint; refetches when url or query change; cancels stale requests. `url = null` waits. */
export function useApi<T>(url: string | null, query?: Query): ApiState<T> {
    const [data, setData] = useState<T | null>(null);
    const [error, setError] = useState<HttpError | null>(null);
    const [loading, setLoading] = useState(url !== null);
    const [tick, setTick] = useState(0);
    const key = useMemo(() => JSON.stringify(query ?? {}), [query]);
    const queryRef = useRef(query);
    queryRef.current = query;

    useEffect(() => {
        if (url === null) {
            setLoading(false);
            return;
        }
        const ac = new AbortController();
        setLoading(true);
        api.get<T>(url, queryRef.current, ac.signal)
            .then((d) => {
                setData(d);
                setError(null);
                setLoading(false);
            })
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(e instanceof HttpError ? e : new HttpError(0, e instanceof Error ? e.message : 'Network error'));
                setLoading(false);
            });
        return () => ac.abort();
    }, [url, key, tick]);

    const reload = useCallback(() => setTick((n) => n + 1), []);
    return { data, error, loading, reload };
}

// ----------------------------------------------------------------------------------------------- numbers

const nf = (): Intl.NumberFormat => new Intl.NumberFormat(getLocale() === 'ur' ? 'ur-PK-u-nu-latn' : 'en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

/** "1250.5" -> "1,250.50". Negative amounts stay with a minus (balances); see `fmtAcc` for statement style. */
export function fmt(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') return '';
    const n = typeof value === 'number' ? value : Number(value);
    return Number.isNaN(n) ? String(value) : nf().format(n);
}

/** Accountant style: negatives in brackets, zero as a dash. */
export function fmtAcc(value: string | number | null | undefined, zeroDash = true): string {
    if (value === null || value === undefined || value === '') return '';
    const n = Number(value);
    if (Number.isNaN(n)) return String(value);
    if (zeroDash && Math.abs(n) < 0.005) return '-';
    return n < 0 ? `(${nf().format(Math.abs(n))})` : nf().format(n);
}

/** Money as integer-cents arithmetic so sums of decimal strings never drift. */
export const cents = (v: string | number | null | undefined): number => Math.round(Number(v || 0) * 100);
export const fromCents = (c: number): string => (c / 100).toFixed(2);

/** Debit-normal accounts show debit-minus-credit, credit-normal the reverse. */
export function signed(account: { normal_balance: 'debit' | 'credit' }, debit: string, credit: string): string {
    const d = cents(debit) - cents(credit);
    return fromCents(account.normal_balance === 'debit' ? d : -d);
}

// ----------------------------------------------------------------------------------------------- dates

const pad = (n: number): string => String(n).padStart(2, '0');
export const isoDay = (d: Date): string => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
export const today = (): string => isoDay(new Date());
export const monthStart = (d = new Date()): string => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-01`;
export const monthEnd = (d = new Date()): string => isoDay(new Date(d.getFullYear(), d.getMonth() + 1, 0));

/** Fiscal year starts in July (accounting.fiscal_year_start_month). */
export function fiscalYearStart(d = new Date(), startMonth = 7): string {
    const y = d.getMonth() + 1 >= startMonth ? d.getFullYear() : d.getFullYear() - 1;
    return `${y}-${pad(startMonth)}-01`;
}

export type RangePreset = 'this_month' | 'last_month' | 'this_quarter' | 'fiscal_year' | 'last_30';

export function presetRange(p: RangePreset): { from: string; to: string } {
    const now = new Date();
    switch (p) {
        case 'this_month':
            return { from: monthStart(now), to: today() };
        case 'last_month': {
            const d = new Date(now.getFullYear(), now.getMonth() - 1, 1);
            return { from: monthStart(d), to: monthEnd(d) };
        }
        case 'this_quarter': {
            const q = Math.floor(now.getMonth() / 3) * 3;
            return { from: isoDay(new Date(now.getFullYear(), q, 1)), to: today() };
        }
        case 'fiscal_year':
            return { from: fiscalYearStart(now), to: today() };
        case 'last_30':
            return { from: isoDay(new Date(now.getTime() - 29 * 86400000)), to: today() };
    }
}

// ----------------------------------------------------------------------------------------------- helpers

/** Reason codes the accounting API returns with 409s. */
export function reasonText(e: unknown): string {
    if (e instanceof HttpError) return e.message;
    return e instanceof Error ? e.message : 'Error';
}

/** Name to show: the Urdu name in Urdu mode when the chart has one. */
export function accountName(a: { name: string; name_ur?: string | null }): string {
    return getLocale() === 'ur' && a.name_ur ? a.name_ur : a.name;
}

/** Download text as a file (client-side CSV; UTF-8 BOM so Excel reads Urdu and PKR correctly). */
export function downloadText(filename: string, text: string, mime = 'text/csv;charset=utf-8'): void {
    const blob = new Blob(['\ufeff', text], { type: mime });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 10_000);
}

export function toCsv(rows: ReadonlyArray<ReadonlyArray<string | number | null | undefined>>): string {
    const cell = (v: string | number | null | undefined): string => {
        const s = v === null || v === undefined ? '' : String(v);
        return /[",\n\r]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
    };
    return rows.map((r) => r.map(cell).join(',')).join('\r\n');
}

/** Page size the API accepts for chart/tree style loads. */
export const BIG = 500;

export const MANUAL_VOUCHERS = ['JV', 'RV', 'PV', 'OB'] as const;

export const SECTIONS = ['current_asset', 'noncurrent_asset', 'current_liability', 'noncurrent_liability', 'equity', 'revenue', 'contra_revenue', 'other_income', 'cost_of_services', 'operating_expense', 'other_expense'] as const;
export const CASH_FLOWS = ['cash', 'operating', 'investing', 'financing'] as const;
