import type { AsyncLoader } from '@/components/form';
import { api } from '@/lib/http';

/** JSON API of the simple "Money in / Money out" screen (routes/finance.php). */
export const FIN = '/finance/money';

export type FinanceKind = 'expense' | 'income' | 'supplier_payment' | 'client_receipt' | 'drawer_topup' | 'drawer_withdrawal' | 'cash_to_bank' | 'bank_to_cash';
export type FinanceStatus = 'posted' | 'pending' | 'rejected' | 'reversed';
export type MoneyMethod = 'cash' | 'bank' | 'wallet';

/** The six plain-language forms; one of them may hold two kinds (drawer in / out, cash to bank and back). */
export type FormKey = 'expense' | 'income' | 'supplier' | 'client' | 'drawer' | 'bank';

export interface FinanceCan {
    view: boolean;
    expense_create: boolean;
    income_create: boolean;
    supplier_pay: boolean;
    client_receive: boolean;
    cash_transfer: boolean;
    expense_approve: boolean;
    reverse: boolean;
}

export interface FinanceOptions {
    enabled: boolean;
    expense_categories: string[];
    income_categories: string[];
    banks: Array<{ id: string; name: string; account_no: string | null }>;
    threshold: string | null;
    cash_in_hand: string | null;
    today: string;
    backdate_days: number;
}

export interface FinanceEntry {
    id: string;
    entry_no: string;
    branch_id: string;
    kind: FinanceKind;
    category: string | null;
    amount: string;
    entry_date: string;
    method: MoneyMethod;
    bank: string | null;
    supplier: string | null;
    client: string | null;
    reference: string | null;
    note: string | null;
    status: FinanceStatus;
    created_by: string | null;
    created_at: string | null;
    decision_note: string | null;
    approved_by: string | null;
    reversed_by: string | null;
    reverse_reason: string | null;
    attachment: string | null;
    can_reverse: boolean;
    can_approve: boolean;
}

export interface PlanLine {
    account_id: string;
    code: string;
    account: string;
    account_ur: string | null;
    role: string | null;
    side: 'debit' | 'credit';
    amount: string;
    effect: 'increase' | 'decrease';
}

export interface Plan {
    lines: PlanLine[];
    allocations: Array<{ invoice_id: string; invoice_no: string; amount: string }>;
    needs_approval: boolean;
    threshold: string | null;
    entry_date: string;
}

export interface EntryBody {
    kind: FinanceKind;
    category?: string | null;
    amount: string;
    entry_date?: string;
    method: MoneyMethod;
    bank_account_id?: string | null;
    supplier_id?: string | null;
    corporate_client_id?: string | null;
    reference?: string | null;
    note?: string | null;
}

/** Roles with a plain-language name in the dictionary (fin.role.<role>). */
export const ROLE_LABELS: ReadonlySet<string> = new Set([
    'cash', 'bank', 'wallet', 'capital', 'drawings', 'ap', 'ar_corporate', 'customer_advances', 'other_income', 'utilities_expense', 'rent_expense', 'salary_expense',
    'courier_expense', 'maintenance_expense', 'reagent_expense', 'misc_expense',
]);

export const EXPENSE_ICONS: Record<string, string> = { rent: 'rent', electricity: 'electricity', salaries: 'salaries', courier: 'courier', repairs: 'repairs', reagents: 'reagents', other: 'other' };

/** Type-ahead against the finance lookup (names only; needs just the matching finance permission, not accounting). */
export function partyLoader(type: 'supplier' | 'corporate'): AsyncLoader {
    return async (q, signal) => {
        const res = await api.get<{ data: Array<{ id: string; label: string; hint: string | null }> }>(`${FIN}/lookup`, { type, q }, signal);
        return res.data.map((r) => ({ value: r.id, label: r.label, description: r.hint ?? undefined }));
    };
}

export function isEditableTarget(el: EventTarget | null): boolean {
    if (!(el instanceof HTMLElement)) return false;
    return el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName);
}
