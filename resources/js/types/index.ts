export type OrderStatus = 'registered' | 'collected' | 'in_progress' | 'awaiting_verification' | 'completed' | 'cancelled';
export type Priority = 'routine' | 'urgent' | 'stat';

export interface Kpi {
    id: string;
    label: string;
    value: string;
    delta: string;
    trend: 'up' | 'down' | 'flat';
    /** true when "up" is good news (e.g. revenue); false for e.g. pending counts */
    upIsGood: boolean;
    spark: number[];
}

export interface RecentOrder {
    id: string;
    orderNo: string;
    patient: string;
    age: number;
    sex: 'M' | 'F';
    tests: string;
    referrer: string;
    status: OrderStatus;
    priority: Priority;
    amount: number;
    createdAt: string;
}

export interface DashboardProps {
    kpis: Kpi[];
    recentOrders: RecentOrder[];
}
