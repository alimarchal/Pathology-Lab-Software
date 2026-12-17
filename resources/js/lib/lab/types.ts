/** Shapes of the lab endpoints (docs/api/lab-contracts.md). Only the fields the bench screens use. */

export type Flag = 'normal' | 'low' | 'high' | 'critical_low' | 'critical_high' | 'abnormal' | null;

export interface Bounds {
    low?: number | null;
    high?: number | null;
    critical_low?: number | null;
    critical_high?: number | null;
    text?: string | null;
    range_id?: string | null;
}

export interface SheetResult {
    id: string;
    status: 'pending' | 'draft' | 'entered' | 'verified' | 'approved' | 'amended';
    value: string | null;
    flag: Flag;
    borderline: boolean;
    critical: boolean;
    critical_called: boolean;
    source: 'manual' | 'analyzer' | 'imported' | null;
    is_default: boolean;
    auto_verified: boolean;
    delta_percent: number | null;
    delta_flag: boolean;
    remarks: string | null;
}

export interface SheetRow {
    parameter_id: string;
    kind: 'parameter' | 'heading';
    parent_id: string | null;
    code?: string;
    name: string;
    unit?: string | null;
    result_type?: 'numeric' | 'text' | 'option' | 'formula' | string;
    decimals?: number | null;
    formula?: string | null;
    is_calculated?: boolean;
    is_reportable?: boolean;
    method?: string | null;
    options?: Array<{ label: string; abnormal: boolean }> | null;
    reference?: Bounds;
    result?: SheetResult | null;
    default_value?: string | null;
    previous?: { value: string | null; flag: Flag; released_at: string | null } | null;
    editable?: boolean;
}

export interface SheetSection {
    order_item_id: string;
    test: { id: string; code: string; name: string; kind: string; method?: string | null };
    status: string;
    tat_due_at: string | null;
    can: { enter: boolean; verify: boolean; approve: boolean };
    narrative: boolean;
    rows: SheetRow[];
}

export interface SheetDepartment {
    department_id: string;
    department: string;
    sections: SheetSection[];
}

export interface Sheet {
    order: { id: string; order_no: string; status: string; priority: string; ordered_at: string | null };
    patient: { id: string; mrn: string; name: string; sex: string; age_days: number; age: string; is_pregnant: boolean };
    departments: SheetDepartment[];
}

export interface LiveValue {
    value: string | null;
    flag: Flag;
    borderline: boolean;
    calculated: boolean;
    unit: string | null;
    reference: string | null;
    delta_percent: number | null;
    delta_flag: boolean;
    critical: boolean;
}

export interface WorklistItem {
    id: string;
    order_id: string;
    status: string;
    tat_due_at: string | null;
    tat_overdue: boolean | number;
    order_no: string;
    priority: string;
    ordered_at: string | null;
    patient_name: string;
    patient_mrn: string;
    sex: string;
    test_id: string;
    test_name: string;
    test_code: string;
    kind: string;
    department_id: string;
    department: string;
    modality: string | null;
    template_name: string | null;
    abnormal_count: number | string;
    critical_count: number | string;
}

export interface SampleRow {
    id: string;
    barcode: string;
    status: string;
    order_id: string;
    order_no: string;
    priority: string;
    patient_name: string;
    patient_mrn: string;
    sample_type: string;
    collected_at: string | null;
    received_at: string | null;
    created_at: string;
}

export interface RejectionReason {
    id: string;
    code: string;
    name: string;
    requires_recollection: boolean;
}

export interface HomeVisit {
    id: string;
    order_id: string;
    order_no: string;
    priority: string;
    patient_name: string;
    patient_mrn: string;
    address: string;
    city: string | null;
    contact_phone: string | null;
    scheduled_date: string;
    slot_start: string | null;
    slot_end: string | null;
    status: 'requested' | 'scheduled' | 'en_route' | 'collected' | 'failed' | 'cancelled';
    notes: string | null;
    failure_reason: string | null;
    tubes_pending: number | string;
}

export interface ReportRow {
    id: string;
    report_no: string;
    order_id: string;
    order_no: string;
    version: number;
    status: 'final' | 'superseded' | 'cancelled';
    is_partial: boolean;
    pages: number | null;
    generated_at: string | null;
    released_at: string | null;
    released_unpaid: boolean;
    held: boolean;
    patient: { id: string; name: string; mrn: string } | null;
}
