export type Relation = 'self' | 'spouse' | 'child' | 'parent' | 'sibling' | 'other';
export const RELATIONS: Relation[] = ['self', 'spouse', 'child', 'parent', 'sibling', 'other'];

/** One selectable patient at the counter (GET /lab/patients/search, /lab/patients/{id}/family). */
export interface PatientCard {
    id: string;
    mrn: string;
    name: string;
    sex: 'male' | 'female' | 'other' | null;
    dob: string | null;
    dob_is_estimated: boolean;
    household_id: string | null;
    relation: Relation | null;
    is_guardian: boolean;
    last_visit_at: string | null;
    visit_count: number;
    balance_due: string;
    phone_hint: string | null;
    is_vip: boolean;
    is_infectious_risk: boolean;
    is_pregnant: boolean;
    alert_note: string | null;
    matched: boolean;
}

export interface FamilyPayload {
    household: { id: string; name: string | null; primary_patient_id: string | null; phone_hint: string | null } | null;
    members: PatientCard[];
}

export type RepeatStatus = 'open_today' | 'within_window' | 'info' | null;

export interface RepeatTest {
    test_id: string;
    code: string;
    name: string;
    status: Exclude<RepeatStatus, null>;
    window_days: number | null;
    last_done_at: string | null;
    days_ago: number | null;
    order_id: string | null;
    order_no: string | null;
    open_order_id: string | null;
    open_order_no: string | null;
    result: { parameter: string; value: string; unit: string | null; flag: string | null; abnormal_count: number; parameter_count: number; order_id: string; order_no: string; at: string } | null;
}

export interface RepeatItem {
    type: 'test' | 'package';
    id: string;
    status: RepeatStatus;
    tests: RepeatTest[];
    tests_total?: number;
}

export interface PreviousResult {
    order_id: string;
    order_no: string;
    at: string;
    parameters: Array<{ name: string; value: string | null; unit: string | null; flag: string | null; range: string | null }>;
}
