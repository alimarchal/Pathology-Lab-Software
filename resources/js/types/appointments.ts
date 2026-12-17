export type AptType = 'lab_visit' | 'home_collection' | 'centre_visit' | 'corporate' | 'imaging';
export type AptSource = 'phone' | 'walk_in' | 'whatsapp' | 'web_link' | 'corporate' | 'portal';
export type AptStatus = 'requested' | 'confirmed' | 'reminded' | 'rescheduled' | 'arrived' | 'dispatched' | 'collected' | 'completed' | 'cancelled' | 'no_show';
export type AptChannel = 'lab' | 'home' | 'imaging';
export type AptAction = 'confirmed' | 'arrived' | 'dispatched' | 'collected' | 'completed' | 'no_show' | 'cancelled' | 'reminded';

export const APT_TYPES: AptType[] = ['lab_visit', 'home_collection', 'centre_visit', 'corporate', 'imaging'];
export const APT_SOURCES: AptSource[] = ['phone', 'walk_in', 'whatsapp', 'web_link', 'corporate', 'portal'];
export const APT_STATUSES: AptStatus[] = ['requested', 'confirmed', 'reminded', 'rescheduled', 'arrived', 'dispatched', 'collected', 'completed', 'cancelled', 'no_show'];

export interface AptResource {
    id: string;
    name: string;
    kind: 'modality' | 'room' | 'route';
    modality?: string | null;
    capacity_per_slot: number;
    daily_capacity: number | null;
    zone_charge: string;
    user_id?: string | null;
}

export interface AptRow {
    id: string;
    appointment_no: string;
    branch_id: string;
    patient_id: string;
    type: AptType;
    source: AptSource;
    status: AptStatus;
    appointment_date: string;
    slot_start: string;
    slot_end: string;
    resource_id: string | null;
    resource_name: string | null;
    city: string | null;
    zone: string | null;
    order_id: string | null;
    estimated_total: string;
    advance_amount: string;
    item_count: number;
    reschedule_count: number;
    patient_name: string;
    patient_mrn: string;
}

export interface Slot {
    start: string;
    end: string;
    capacity: number;
    booked: number;
    open: number;
    past: boolean;
}

export interface DaySlots {
    date: string;
    closed: string | null;
    slots: Slot[];
    daily: { capacity: number; booked: number } | null;
}

export interface CalendarBooking {
    id: string;
    appointment_no: string;
    status: AptStatus;
    type: AptType;
    start: string;
    end: string;
    patient_name: string;
    patient_mrn: string;
    order_id: string | null;
}

export interface CalendarColumn {
    resource: AptResource | null;
    closed: string | null;
    daily: { capacity: number; booked: number } | null;
    slots: Slot[];
    appointments: CalendarBooking[];
}

export interface HistoryEntry {
    id: string;
    event: string;
    from: string | null;
    to: string | null;
    reason: string | null;
    meta: Record<string, unknown> | null;
    at: string;
    actor: string | null;
}

export interface MessageRow {
    id: string;
    kind: string;
    channel: 'whatsapp' | 'sms' | 'email';
    status: 'pending' | 'sent' | 'failed' | 'link' | 'skipped';
    error: string | null;
    sent_at: string | null;
    created_at: string;
}

export interface AptDetail {
    id: string;
    appointment_no: string;
    status: AptStatus;
    type: AptType;
    source: AptSource;
    date: string;
    slot_start: string;
    slot_end: string;
    starts_at: string;
    patient: { id: string; mrn: string; name: string; sex: string | null; dob: string | null; phone: string | null };
    resource: { id: string; name: string; kind: string; modality: string | null } | null;
    address: string | null;
    city: string | null;
    zone: string | null;
    notes: string | null;
    visit_charge: string;
    estimated_total: string;
    advance: { amount: string; method: string | null; reference: string | null; received_at: string | null };
    items: Array<{ id: string; item_type: 'test' | 'package'; test_id: string | null; package_id: string | null; est_price: string; name: string; code: string }>;
    prep: string[];
    capacity_override_reason: string | null;
    reschedule_count: number;
    order: { id: string; order_no: string; status: string } | null;
    home_visit: { id: string; status: string } | null;
    history: HistoryEntry[];
    messages: MessageRow[];
    actions: AptAction[];
    can: { edit: boolean; reschedule: boolean; cancel: boolean; convert: boolean; remind: boolean; override: boolean };
}

export interface RouteStop {
    seq: number;
    id: string;
    appointment_no: string;
    status: AptStatus;
    start: string;
    end: string;
    route: string | null;
    patient_name: string;
    patient_mrn: string;
    sex: string | null;
    age: number | null;
    phone: string | null;
    address: string | null;
    city: string | null;
    zone: string | null;
    notes: string | null;
    maps_url: string | null;
    tests: string[];
    fasting: boolean;
    to_collect: string;
    has_order: boolean;
}

export interface AptSettings {
    public_booking_enabled: boolean;
    public_link_version: number;
    public_types: AptType[];
    min_notice_minutes: number;
    max_advance_days: number;
    public_cancel_cutoff_minutes: number;
    send_confirmation: boolean;
    send_reminders: boolean;
    channels: Array<'whatsapp' | 'sms' | 'email'>;
    public_url: string | null;
}

export interface ScheduleWindow {
    id?: string;
    channel: AptChannel;
    collection_centre_id: string | null;
    resource_id: string | null;
    weekday: number;
    opens_at: string;
    closes_at: string;
    slot_minutes: number;
    capacity: number;
    is_active: boolean;
}

export interface Blackout {
    id: string;
    date_from: string;
    date_to: string;
    reason: string;
    resource_id: string | null;
    collection_centre_id: string | null;
}
