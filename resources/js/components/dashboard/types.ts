/** Props of the dashboard (app/Services/Admin/DashboardService + DashboardTiles). A section is absent when the user may not see it. */
export type TileKey =
    | 'orders_today' | 'reports_pending' | 'collected_today' | 'expenses_month' | 'dues_total' | 'open_shifts' | 'to_collect' | 'to_receive' | 'to_enter' | 'overdue'
    | 'to_verify' | 'to_approve' | 'critical_calls' | 'issued_today' | 'appointments_today' | 'no_shows_today' | 'home_pending' | 'transfers_incoming' | 'transfers_outgoing'
    | 'low_stock' | 'expiring' | 'open_pos' | 'qc_attention' | 'repeat_tests_today';

export interface Tile {
    key: TileKey;
    /** Count, or a numeric string when `money`. */
    value: number | string;
    money: boolean;
    href: string | null;
    /** Second number under the tile: billed today (money), patients today or overdue invoices (count). */
    hint: number | string | null;
}

export interface Point {
    date: string;
    orders?: number;
    net?: string;
    collected?: string;
}

export interface Total<V> {
    value: V;
    delta_percent: number | null;
}

export interface LatestOrder {
    id: string;
    order_no: string;
    patient: string;
    status: string;
    at: string;
}

export interface WaitingLine {
    id: string;
    order_id: string;
    kind: string;
    order_no: string;
    patient: string;
    test: string;
    due_at: string | null;
}

export interface DashboardStats {
    today: string;
    range: { from: string; to: string; days: number };
    branch_id: string | null;
    tiles: Tile[];
    /** Stages of the lab's work that are not a tile, zeros included. */
    work: Tile[];
    /** What else needs a look; never zero. */
    attention: Tile[];
    sections: {
        activity?: { days: Point[]; months: Point[]; orders?: Total<number> };
        revenue?: { net: Total<string>; collected: Total<string> };
    };
    lists: { orders?: LatestOrder[]; queue?: { stage: 'to_enter' | 'to_verify' | 'to_approve'; rows: WaitingLine[] } };
    can: { operations: boolean; money: boolean };
}

export interface RangeCoverage {
    parameters: number;
    with_range: number;
    needed: number;
    percent: number;
}

export interface SignoffHint {
    unreviewed_ranges: number;
    unreviewed_templates: number;
    blocking: boolean;
}

/** The extra charts (app/Services/Admin/DashboardInsights), loaded on demand. */
export interface Insights {
    payment_mix?: Array<{ method: string; count: number; amount: string }>;
    top_tests?: Array<{ id: string; name: string; count: number; revenue?: string }>;
    funnel?: Record<'collected' | 'received' | 'resulted' | 'approved' | 'released', number>;
    tat_median?: { hours: number; lines: number } | null;
    branch_compare?: Array<{ id: string; name: string; orders?: number; revenue?: string }>;
}
