export type Stage = 'booked' | 'collected' | 'processing' | 'ready' | 'cancelled';

export interface DoctorReport {
    id: string;
    report_no: string;
    version: number;
    group_label: string | null;
    released_at: string;
    can_download: boolean;
    blocked_reason: 'consent' | 'confidential' | null;
}

export interface DoctorOrder {
    id: string;
    order_no: string;
    ordered_at: string;
    stage: Stage;
    priority: string;
    patient: { name: string; sex: string; age: number; mrn: string };
    reports: DoctorReport[];
}

export interface StageCounts {
    booked: number; collected: number; processing: number; ready: number; cancelled: number; total: number; patients: number;
}

export interface DoctorProfile {
    name: string; code: string; kind: string; specialization: string | null; qualification: string | null; pmdc_no: string | null;
    phone: string | null; email: string | null; notify_email: boolean; last_login_at: string | null;
}
