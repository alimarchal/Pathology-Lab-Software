import type { Paginated } from '@/types/shared';

export interface PatientRow {
    id: string;
    mrn: string;
    name: string;
    sex: 'male' | 'female' | 'other' | null;
    dob: string | null;
    city: string | null;
    is_vip: boolean;
    is_infectious_risk: boolean;
    is_pregnant: boolean;
    alert_note: string | null;
    created_at: string;
}

export interface PatientDetail extends Omit<PatientRow, 'city' | 'created_at'> {
    phone: string | null;
    cnic: string | null;
    email: string | null;
    address: string | null;
    city: string | null;
    guardian_name: string | null;
    blood_group: string | null;
    dob_is_estimated: boolean;
    is_difficult_draw: boolean;
    merged_into_id: string | null;
    /** Staff switch: never send this patient WhatsApp messages. */
    do_not_whatsapp?: boolean;
    /** The patient's number replied STOP on WhatsApp (read-only; lifted only by START). */
    whatsapp_opted_out?: boolean;
}

export interface PatientSummary {
    balance_due: string;
    billed: string;
    paid: string;
    invoice_count: number;
    open_invoices: Array<{ id: string; invoice_no: string; total: string; balance: string; due_date: string | null; status: string }>;
    order_count: number;
    last_order_at: string | null;
}

export interface TimelineEvent {
    type: 'order' | 'invoice' | 'payment' | 'report';
    at: string;
    id: string;
    title: string;
    status: string;
    amount: string | null;
}

export interface DuplicateCandidate {
    id: string;
    mrn: string;
    name: string;
    sex: string | null;
    dob: string | null;
    /** likely (same name + birth date: blocks until confirmed), possible (warns), family (same phone / CNIC only: a family member, never a blocker) */
    strength: 'likely' | 'possible' | 'family';
    blocking: boolean;
    household_id: string | null;
    relation: string | null;
}

export type OrderStatus = 'registered' | 'sample_collected' | 'in_progress' | 'completed' | 'cancelled' | string;

export interface OrderRow {
    id: string;
    order_no: string;
    patient_id: string;
    referrer_id: string | null;
    corporate_client_id: string | null;
    collection_centre_id: string | null;
    source: string;
    status: OrderStatus;
    priority: 'routine' | 'urgent' | 'stat' | string;
    ordered_at: string;
    patient_name: string;
    patient_mrn: string;
    invoice_total: string | null;
    invoice_balance: string | null;
    invoice_id: string | null;
}

export interface InvoiceRow {
    id: string;
    invoice_no: string;
    order_id: string;
    patient_id: string;
    status: string;
    due_date: string | null;
    subtotal: string;
    discount_total: string;
    tax_total: string;
    total: string;
    amount_paid: string;
    balance: string;
    created_at: string;
    patient_name: string;
    patient_mrn: string;
}

export interface OrderItemRow {
    id: string;
    parent_item_id: string | null;
    item_type: string;
    test_id: string | null;
    package_id: string | null;
    list_price: string;
    discount_amount: string;
    net_price: string;
    status: string;
    tat_due_at: string | null;
    test_name: string;
    test_code: string;
}

export interface SampleRow {
    id: string;
    barcode: string;
    status: string;
    sample_type_id: string | null;
    container_id: string | null;
    collected_at: string | null;
    received_at: string | null;
}

export interface PaymentRow {
    id: string;
    receipt_no: string;
    method: string;
    amount: string;
    status: string;
    received_at: string;
    reference?: string | null;
}

export interface CatalogItem {
    type: 'test' | 'package';
    id: string;
    code: string;
    name: string;
    price: string;
    department: { id: string; name: string; code: string } | null;
    sample_type: string | null;
    tat_hours: number | null;
    fasting: boolean;
    sex: string;
    aliases: string[];
    includes: string[];
    /** The test has no price (list or base): it needs an override price at the counter or a price set by a manager. */
    price_needed?: boolean;
}

export interface DepartmentRef {
    id: string;
    name: string;
    code: string;
}

export interface Quote {
    price_list_id: string | null;
    lines: Array<{ type: string; id: string; code: string; name: string; price: string; includes: string[]; price_needed?: boolean; price_source?: 'list' | 'override' | 'missing' }>;
    unpriced_count?: number;
    can_override_price?: boolean;
    subtotal: string;
    coupon_discount: string;
    manual_discount: string;
    discount_needs_approval: boolean;
    total: string;
    warnings: string[];
    /** Insurance module only: the split of an insured order, and what the patient pays at the counter. */
    insurance?: import('@/components/insurance/OrderInsurancePanel').InsQuote | null;
    patient_total?: string;
}

export interface ShiftSummary {
    shift_id: string;
    user_id: string;
    status: 'open' | 'closed';
    opened_at: string;
    closed_at: string | null;
    opening_cash: string;
    payments_by_method: Record<string, string>;
    refunds_by_method: Record<string, string>;
    expected_cash: string;
    counted_cash: string | null;
    variance: string | null;
}

export interface ShiftRow {
    id: string;
    user_id: string;
    user_name: string | null;
    branch_id: string;
    status: 'open' | 'closed';
    opened_at: string;
    closed_at: string | null;
    opening_cash: string;
    expected_cash: string | null;
    counted_cash: string | null;
    variance: string | null;
    notes: string | null;
}

export interface ApprovalRow {
    id: string;
    kind: 'discount' | 'waiver' | 'refund';
    status: 'pending' | 'approved' | 'rejected' | 'cancelled';
    subject_type: string;
    subject_id: string;
    payload: Record<string, string | number>;
    reason: string;
    requested_by: string;
    decided_by: string | null;
    decided_at: string | null;
    decision_note: string | null;
    created_at: string;
}

export interface CouponRow {
    id: string;
    code: string;
    name: string;
    kind: 'percent' | 'flat' | 'free_test' | 'free_package';
    value: string;
    test_id: string | null;
    package_id: string | null;
    max_discount_amount: string | null;
    min_invoice_amount: string;
    valid_from: string | null;
    valid_to: string | null;
    max_redemptions: number | null;
    max_per_patient: number | null;
    referrer_id: string | null;
    corporate_client_id: string | null;
    is_active: boolean;
    times_used: number | string;
    discount_given: string;
    created_at: string;
}

export interface DiscountRow {
    id: string;
    mode: string;
    value: string;
    amount: string;
    reason: string;
    source: string;
    created_at: string;
    approved_at: string | null;
    invoice_id: string;
    invoice_no: string;
    patient_name: string | null;
    patient_mrn: string | null;
    requested_by_name: string | null;
    approved_by_name: string | null;
    coupon_code: string | null;
    type_name: string | null;
}

export interface CommissionRow {
    id: string;
    referrer_id: string;
    referrer_name: string | null;
    invoice_item_id: string;
    payout_id: string | null;
    basis_amount: string;
    rate_type: string;
    rate: string;
    commission_amount: string;
    status: string;
    accrued_at: string;
}

export interface PayoutRow {
    id: string;
    payout_no: string;
    referrer_id: string;
    referrer_name: string | null;
    period_from: string;
    period_to: string;
    total_amount: string;
    method: string;
    status: string;
    paid_at: string | null;
    reference: string | null;
}

export interface DayClose {
    date: string;
    branch_id: string | null;
    collections_by_method: Record<string, { count: number; total: string }>;
    refunds_by_method: Record<string, { count: number; total: string }>;
    net_collection: string;
    net_cash: string;
    invoices: { count: number; gross: string; discounts: string; net: string; outstanding: string };
    waivers: { count: number; total: string };
    shifts: Array<{ id: string; user_id: string; status: string; opened_at: string; closed_at: string | null; opening_cash: string; expected_cash: string | null; counted_cash: string | null; variance: string | null }>;
    open_shifts: number;
}

export type PagedProps<K extends string, T> = { [P in K]: Paginated<T> } & { filters: Record<string, string> };

export const PAYMENT_METHODS = ['cash', 'card', 'bank_transfer', 'cheque', 'wallet', 'online'] as const;
export type PaymentMethod = (typeof PAYMENT_METHODS)[number];
