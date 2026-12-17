import { useState } from 'react';
import { Head } from '@inertiajs/react';
import { ArrowDownRight, ArrowUpRight, Download, Minus, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, CardHeader, Table, Tabs, type Column, type Tone } from '@/components/ui';
import { cn } from '@/lib/cn';
import type { DashboardProps, Kpi, OrderStatus, Priority, RecentOrder } from '@/types';

// Static placeholder data; swap for server props (`DashboardProps`) once the API exists.
const placeholder: DashboardProps = {
    kpis: [
        { id: 'orders', label: 'Orders today', value: '148', delta: '+12%', trend: 'up', upIsGood: true, spark: [8, 11, 9, 14, 13, 17, 19] },
        { id: 'revenue', label: 'Revenue today', value: 'Rs 286,400', delta: '+8.4%', trend: 'up', upIsGood: true, spark: [12, 10, 14, 15, 13, 18, 20] },
        { id: 'pending', label: 'Pending results', value: '37', delta: '-5', trend: 'down', upIsGood: false, spark: [20, 22, 19, 21, 18, 16, 14] },
        { id: 'tat', label: 'Avg. turnaround', value: '3h 12m', delta: '-18m', trend: 'down', upIsGood: false, spark: [18, 17, 19, 15, 14, 13, 12] },
    ],
    recentOrders: [
        { id: '1', orderNo: 'ORD-24817', patient: 'Ayesha Khan', age: 34, sex: 'F', tests: 'CBC, HbA1c, Lipid Profile', referrer: 'Dr. Imran Sheikh', status: 'awaiting_verification', priority: 'routine', amount: 4800, createdAt: '10:42' },
        { id: '2', orderNo: 'ORD-24816', patient: 'Muhammad Bilal', age: 52, sex: 'M', tests: 'Troponin I, ECG Panel', referrer: 'Dr. Sana Malik', status: 'in_progress', priority: 'stat', amount: 3200, createdAt: '10:31' },
        { id: '3', orderNo: 'ORD-24815', patient: 'Fatima Zahra', age: 27, sex: 'F', tests: 'TSH, Vitamin D', referrer: 'Walk-in', status: 'collected', priority: 'routine', amount: 5600, createdAt: '10:18' },
        { id: '4', orderNo: 'ORD-24814', patient: 'Hassan Raza', age: 61, sex: 'M', tests: 'LFT, RFT, Urine R/E', referrer: 'Dr. Imran Sheikh', status: 'completed', priority: 'routine', amount: 3900, createdAt: '09:57' },
        { id: '5', orderNo: 'ORD-24813', patient: 'Zainab Ali', age: 8, sex: 'F', tests: 'CBC, Widal', referrer: 'Dr. Naila Hussain', status: 'registered', priority: 'urgent', amount: 1800, createdAt: '09:44' },
        { id: '6', orderNo: 'ORD-24812', patient: 'Usman Tariq', age: 45, sex: 'M', tests: 'HbA1c, Fasting Glucose', referrer: 'Walk-in', status: 'completed', priority: 'routine', amount: 2100, createdAt: '09:20' },
        { id: '7', orderNo: 'ORD-24811', patient: 'Hina Siddiqui', age: 39, sex: 'F', tests: 'Ferritin, CBC', referrer: 'Dr. Sana Malik', status: 'cancelled', priority: 'routine', amount: 2400, createdAt: '09:05' },
    ],
};

const statusMeta: Record<OrderStatus, { label: string; tone: Tone }> = {
    registered: { label: 'Registered', tone: 'neutral' },
    collected: { label: 'Collected', tone: 'accent' },
    in_progress: { label: 'In progress', tone: 'warning' },
    awaiting_verification: { label: 'Awaiting verification', tone: 'warning' },
    completed: { label: 'Completed', tone: 'success' },
    cancelled: { label: 'Cancelled', tone: 'danger' },
};
const priorityMeta: Record<Priority, { label: string; tone: Tone }> = {
    routine: { label: 'Routine', tone: 'neutral' },
    urgent: { label: 'Urgent', tone: 'warning' },
    stat: { label: 'STAT', tone: 'danger' },
};

function Sparkline({ data, className }: { data: number[]; className?: string }) {
    const max = Math.max(...data);
    const min = Math.min(...data);
    const span = max - min || 1;
    const pts = data.map((v, i) => `${(i / (data.length - 1)) * 100},${28 - ((v - min) / span) * 24}`).join(' ');
    return (
        <svg viewBox="0 0 100 32" preserveAspectRatio="none" className={cn('h-8 w-24', className)} aria-hidden>
            <polyline points={pts} fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
        </svg>
    );
}

function KpiCard({ kpi }: { kpi: Kpi }) {
    const good = kpi.trend === 'flat' ? null : (kpi.trend === 'up') === kpi.upIsGood;
    const Icon = kpi.trend === 'up' ? ArrowUpRight : kpi.trend === 'down' ? ArrowDownRight : Minus;
    return (
        <Card className="p-5">
            <p className="text-[13px] font-medium text-ink-3">{kpi.label}</p>
            <p className="mt-2 text-[28px] leading-9 font-semibold tracking-tight text-ink tabular-nums">{kpi.value}</p>
            <div className="mt-3 flex items-end justify-between">
                <span className={cn('inline-flex items-center gap-0.5 text-[13px] font-medium whitespace-nowrap', good === null ? 'text-ink-3' : good ? 'text-success' : 'text-danger')}>
                    <Icon className="size-4" aria-hidden />
                    {kpi.delta}
                    <span className="ml-1 font-normal text-ink-3">vs yday</span>
                </span>
                <Sparkline data={kpi.spark} className="text-accent/70" />
            </div>
        </Card>
    );
}

type Filter = 'all' | 'pending' | 'completed';

export default function Dashboard() {
    const [filter, setFilter] = useState<Filter>('all');
    const { kpis, recentOrders } = placeholder;

    const rows = recentOrders.filter((o) =>
        filter === 'all' ? true : filter === 'completed' ? o.status === 'completed' : o.status !== 'completed' && o.status !== 'cancelled',
    );

    const columns: Column<RecentOrder>[] = [
        { key: 'no', header: 'Order', cell: (o) => <span className="font-medium text-ink tabular-nums">{o.orderNo}</span> },
        {
            key: 'patient',
            header: 'Patient',
            cell: (o) => (
                <div className="leading-tight">
                    <p className="font-medium text-ink">{o.patient}</p>
                    <p className="text-xs text-ink-3">{o.age}y · {o.sex === 'F' ? 'Female' : 'Male'}</p>
                </div>
            ),
        },
        { key: 'tests', header: 'Tests', cell: (o) => <span className="block max-w-[220px] truncate text-ink-2">{o.tests}</span> },
        { key: 'referrer', header: 'Referrer', cell: (o) => <span className="text-ink-2">{o.referrer}</span> },
        { key: 'priority', header: 'Priority', cell: (o) => <Badge tone={priorityMeta[o.priority].tone}>{priorityMeta[o.priority].label}</Badge> },
        { key: 'status', header: 'Status', cell: (o) => <Badge dot tone={statusMeta[o.status].tone}>{statusMeta[o.status].label}</Badge> },
        { key: 'amount', header: 'Amount', align: 'right', cell: (o) => `Rs ${o.amount.toLocaleString('en-US')}` },
        { key: 'time', header: 'Time', align: 'right', cell: (o) => <span className="text-ink-3">{o.createdAt}</span> },
    ];

    return (
        <AppLayout title="Dashboard" actions={<NewOrderButton />}>
            <Head title="Dashboard" />
            <div className="mb-6">
                <h2 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">Good morning, Ali</h2>
                <p className="mt-1 text-[15px] text-ink-3">Here is what is happening at Main Branch today.</p>
            </div>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
                {kpis.map((k) => (
                    <KpiCard key={k.id} kpi={k} />
                ))}
            </div>

            <Card className="mt-6 overflow-hidden">
                <CardHeader
                    title="Recent orders"
                    description="Latest activity across all departments"
                    action={
                        <div className="flex items-center gap-3">
                            <Tabs
                                value={filter}
                                onChange={setFilter}
                                items={[
                                    { key: 'all', label: 'All' },
                                    { key: 'pending', label: 'Pending' },
                                    { key: 'completed', label: 'Completed' },
                                ]}
                            />
                            <Button size="sm" icon={<Download className="size-3.5" />}>
                                Export
                            </Button>
                        </div>
                    }
                />
                <Table columns={columns} rows={rows} rowKey={(o) => o.id} caption="Recent orders" />
            </Card>
        </AppLayout>
    );
}

function NewOrderButton() {
    return (
        <Button variant="primary" size="sm" icon={<Plus className="size-4" />}>
            New order
        </Button>
    );
}
