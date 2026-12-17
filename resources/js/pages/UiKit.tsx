import { useCallback, useState } from 'react';
import { Link } from '@inertiajs/react';
import { Bell, Inbox, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, CardHeader, Checkbox, EmptyState, Input, MenuItem, Popover, Select, Sheet, Skeleton, Switch, Table, Tabs, Textarea, useToast, type Tone } from '@/components/ui';
import { AsyncSelect, DateField, DateTimeField, MoneyInput, PatientQuickCreateSheet, PhoneInput, TimeField, toOption, useApiForm, useConfirm, Form, FormAlert, FormSection, type AsyncLoader, type AsyncOption } from '@/components/form';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { PrintButton, PrintHeader } from '@/components/print';
import { Can, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { formatMoney } from '@/lib/format';

/* ---------- demo data (client-side "server") ---------- */
interface DemoOrder {
    id: string;
    order_no: string;
    patient: string;
    patient_id: string;
    mrn: string;
    referrer: string;
    tests: string;
    status: 'registered' | 'in_progress' | 'completed' | 'cancelled';
    priority: 'routine' | 'urgent' | 'stat';
    amount: number;
    paid: boolean;
    ordered_at: string;
}

const NAMES = ['Ayesha Khan', 'Bilal Ahmed', 'Sana Malik', 'Usman Tariq', 'Hira Siddiqui', 'Zain Abbas', 'Maryam Noor', 'Farhan Ali', 'Noor Fatima', 'Imran Shah', 'Saad Raza', 'Iqra Javed'];
const REFERRERS = ['Dr. Khan', 'Dr. Rehman', 'Dr. Shahid', 'Self', 'City Clinic'];
const TESTS = ['CBC, ESR', 'LFT, Lipid profile', 'HbA1c', 'Thyroid profile (TSH, T3, T4)', 'Urine R/E', 'Widal, Typhidot, Dengue NS1, Malaria parasite', 'Ultrasound abdomen', 'Vitamin D, B12'];

function rng(seed: number): () => number {
    let a = seed;
    return () => {
        a = (a + 0x6d2b79f5) | 0;
        let t = Math.imul(a ^ (a >>> 15), 1 | a);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

const DEMO: DemoOrder[] = (() => {
    const r = rng(7);
    const pick = <T,>(a: readonly T[]): T => a[Math.floor(r() * a.length)] as T;
    return Array.from({ length: 83 }, (_, i) => {
        const pi = Math.floor(r() * NAMES.length);
        const d = new Date(2026, 11, 17 - Math.floor(r() * 40), 8 + Math.floor(r() * 9), Math.floor(r() * 60));
        return {
            id: `00000000-0000-7000-8000-${String(i).padStart(12, '0')}`,
            order_no: `ORD-${String(2600 + i)}`,
            patient: NAMES[pi] ?? '',
            patient_id: `p${pi}`,
            mrn: `MRN-${String(1000 + pi * 7)}`,
            referrer: pick(REFERRERS),
            tests: pick(TESTS),
            status: pick(['registered', 'in_progress', 'completed', 'completed', 'cancelled'] as const),
            priority: pick(['routine', 'routine', 'urgent', 'stat'] as const),
            amount: Math.round(r() * 9000 + 500),
            paid: r() > 0.3,
            ordered_at: d.toISOString(),
        };
    }).sort((a, b) => b.ordered_at.localeCompare(a.ordered_at));
})();

type Mode = 'normal' | 'empty' | 'error' | 'slow';

function runDemoQuery(qs: string): Record<string, unknown> {
    const sp = new URLSearchParams(qs);
    const f = (k: string) => sp.get(`filter[${k}]`) ?? '';
    let rows = DEMO.filter((o) => {
        if (f('status') && o.status !== f('status')) return false;
        if (f('priority') && !f('priority').split(',').includes(o.priority)) return false;
        if (f('from') && o.ordered_at.slice(0, 10) < f('from')) return false;
        if (f('to') && o.ordered_at.slice(0, 10) > f('to')) return false;
        if (f('amount_min') && o.amount < Number(f('amount_min'))) return false;
        if (f('amount_max') && o.amount > Number(f('amount_max'))) return false;
        if (f('unpaid') === '1' && o.paid) return false;
        if (f('patient_id') && o.patient_id !== f('patient_id')) return false;
        if (f('referrer') && o.referrer !== f('referrer')) return false;
        if (f('patient_name') && !o.patient.toLowerCase().includes(f('patient_name').toLowerCase())) return false;
        return true;
    });
    const sort = sp.get('sort');
    if (sort) {
        const key = sort.replace(/^-/, '') as keyof DemoOrder;
        const dir = sort.startsWith('-') ? -1 : 1;
        rows = [...rows].sort((a, b) => (a[key] > b[key] ? dir : a[key] < b[key] ? -dir : 0));
    }
    const per = Number(sp.get('per_page') ?? 10);
    const page = Number(sp.get('page') ?? 1);
    const total = rows.length;
    const last = Math.max(1, Math.ceil(total / per));
    const slice = rows.slice((page - 1) * per, page * per);
    return { data: slice, current_page: page, last_page: last, per_page: per, total, from: total ? (page - 1) * per + 1 : null, to: total ? (page - 1) * per + slice.length : null };
}

const demoPatients: AsyncLoader = (q) =>
    new Promise((resolve) =>
        window.setTimeout(
            () => resolve(NAMES.map((n, i): AsyncOption => ({ value: `p${i}`, label: n, description: `MRN-${1000 + i * 7}` })).filter((o) => o.label.toLowerCase().includes(q.toLowerCase()))),
            180,
        ),
    );
const demoReferrers: AsyncLoader = (q) => Promise.resolve(REFERRERS.map((n): AsyncOption => ({ value: n, label: n })).filter((o) => o.label.toLowerCase().includes(q.toLowerCase())));

const statusTone: Record<DemoOrder['status'], Tone> = { registered: 'neutral', in_progress: 'accent', completed: 'success', cancelled: 'danger' };
const priorityTone: Record<DemoOrder['priority'], Tone> = { routine: 'neutral', urgent: 'warning', stat: 'danger' };

const FILTERS: FilterDef[] = [
    { key: 'patient_name', type: 'text', label: 'Patient name' },
    { key: 'status', type: 'select', label: 'Status', options: [{ value: 'registered', label: 'Registered' }, { value: 'in_progress', label: 'In progress' }, { value: 'completed', label: 'Completed' }, { value: 'cancelled', label: 'Cancelled' }] },
    { key: 'priority', type: 'multiselect', label: 'Priority', options: [{ value: 'routine', label: 'Routine' }, { value: 'urgent', label: 'Urgent' }, { value: 'stat', label: 'STAT' }] },
    { key: 'date', type: 'dateRange', label: 'Ordered', fromKey: 'from', toKey: 'to' },
    { key: 'amount', type: 'numberRange', label: 'Amount', minKey: 'amount_min', maxKey: 'amount_max', step: 100 },
    { key: 'unpaid', type: 'boolean', label: 'Unpaid only' },
    { key: 'patient_id', type: 'async', label: 'Patient', loader: demoPatients },
    { key: 'referrer', type: 'async', label: 'Referrer', loader: demoReferrers },
];

const COLUMNS: DataListColumn<DemoOrder>[] = [
    { key: 'order_no', header: 'Order', sortKey: 'order_no', required: true, card: 'subtitle', cell: (o) => <span className="font-medium whitespace-nowrap tabular-nums">{o.order_no}</span> },
    { key: 'patient', header: 'Patient', sortKey: 'patient', required: true, card: 'title', cell: (o) => <span className="font-medium">{o.patient}</span> },
    { key: 'mrn', header: 'MRN', show: 'lg', cell: (o) => <span className="text-ink-3 tabular-nums">{o.mrn}</span> },
    { key: 'tests', header: 'Tests', show: 'xl', printWidth: 3, cell: (o) => <span className="block max-w-[22rem] truncate">{o.tests}</span>, value: (o) => o.tests },
    { key: 'referrer', header: 'Referrer', show: 'lg', defaultHidden: false, cell: (o) => o.referrer },
    { key: 'priority', header: 'Priority', cell: (o) => <Badge tone={priorityTone[o.priority]}>{o.priority.toUpperCase()}</Badge>, value: (o) => o.priority.toUpperCase() },
    { key: 'status', header: 'Status', card: 'badge', cell: (o) => <Badge tone={statusTone[o.status]} dot>{o.status.replace('_', ' ')}</Badge>, value: (o) => o.status.replace('_', ' ') },
    { key: 'amount', header: 'Amount', sortKey: 'amount', align: 'end', cell: (o) => formatMoney(o.amount), value: (o) => formatMoney(o.amount) },
    { key: 'paid', header: 'Paid', defaultHidden: true, cell: (o) => (o.paid ? 'Yes' : 'No') },
    { key: 'ordered_at', header: 'Ordered', sortKey: 'ordered_at', align: 'end', cell: (o) => new Date(o.ordered_at).toLocaleDateString('en-GB'), value: (o) => new Date(o.ordered_at).toLocaleDateString('en-GB') },
];

function Section({ id, title, description, children }: { id: string; title: string; description?: string; children: React.ReactNode }) {
    return (
        <section id={id} aria-labelledby={`${id}-h`} className="scroll-mt-20">
            <div className="mb-3">
                <h2 id={`${id}-h`} className="text-[20px] font-semibold tracking-tight text-ink">{title}</h2>
                {description ? <p className="text-[13px] text-ink-3">{description}</p> : null}
            </div>
            {children}
        </section>
    );
}

const TONES: Tone[] = ['neutral', 'accent', 'success', 'warning', 'danger'];

export default function UiKit() {
    const { t, locale, setLocale } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const { can } = usePermission();
    const [mode, setMode] = useState<Mode>('normal');
    const [tab, setTab] = useState<'a' | 'b' | 'c'>('a');
    const [sheet, setSheet] = useState<null | 'right' | 'bottom' | 'center'>(null);
    const [quick, setQuick] = useState(false);
    const [patient, setPatient] = useState<AsyncOption | null>(null);
    const [amount, setAmount] = useState('');
    const [phone, setPhone] = useState('');
    const [date, setDate] = useState('');
    const [time, setTime] = useState('');
    const [dt, setDt] = useState('');
    const [on, setOn] = useState(true);
    const [checked, setChecked] = useState(false);
    const form = useApiForm({ email: '', note: '' });

    const fetcher = useCallback(
        async (qs: string): Promise<Record<string, unknown>> => {
            await new Promise((r) => window.setTimeout(r, mode === 'slow' ? 1800 : 120));
            if (mode === 'error') throw new Error('Demo server error: the list could not be loaded.');
            if (mode === 'empty') return { data: [], current_page: 1, last_page: 1, per_page: 10, total: 0, from: null, to: null };
            return runDemoQuery(qs);
        },
        [mode],
    );
    const list = useFetchList<DemoOrder>('/ui-kit/demo', { fetcher, defaults: { sort: '-ordered_at', perPage: 10 } });

    const submitDemo = async () => {
        try {
            await form.submit('POST', '/ui-kit/demo-422');
        } catch {
            /* errors are shown on the fields */
        }
    };

    return (
        <AppLayout title="UI kit" wide>
            <div className="flex flex-col gap-10">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">Foundation kit</h2>
                        <p className="mt-1 max-w-2xl text-[15px] text-ink-3">Every shared component for visual QA. Local environment only. Switch theme and language from the account menu; resize to 375 / 768 / 1024 / 1440.</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={() => setLocale(locale === 'en' ? 'ur' : 'en')}>{locale === 'en' ? 'اردو (RTL)' : 'English (LTR)'}</Button>
                        {(['403', '404', '419', '500'] as const).map((s) => (
                            <Link key={s} href={`/ui-kit/errors/${s}`} className="inline-flex h-9 items-center rounded-[10px] bg-surface px-3 text-[13px] font-medium text-ink shadow-sm hover:bg-hover">{s} page</Link>
                        ))}
                    </div>
                </div>

                <Section id="datalist" title="DataList" description="Server-driven list kit: URL state, hidden filter panel, chips, views, columns, density, print. Demo data is client-side.">
                    <div className="mb-3 flex flex-wrap items-center gap-2 text-[13px] text-ink-3">
                        <span>Simulate:</span>
                        <Tabs<Mode> value={mode} onChange={setMode} items={[{ key: 'normal', label: 'Normal' }, { key: 'slow', label: 'Slow' }, { key: 'empty', label: 'Empty' }, { key: 'error', label: 'Error' }]} />
                    </div>
                    <DataList<DemoOrder>
                        id="kit-orders"
                        title="Orders"
                        list={list}
                        rows={list.rows}
                        meta={list.meta}
                        error={list.error?.message ?? null}
                        columns={COLUMNS}
                        filters={FILTERS}
                        searchKey="patient_name"
                        searchPlaceholder="Search patient name"
                        rowKey={(o) => o.id}
                        onRowClick={(o) => toast.info(`Open ${o.order_no}`)}
                        emptyTitle="No orders yet"
                        emptyDescription="Orders you register at the counter appear here."
                        toolbar={<Can perm="orders.create"><Button variant="primary" icon={<Plus className="size-4" aria-hidden />}>New order</Button></Can>}
                    />
                </Section>

                <Section id="buttons" title="Buttons, badges, tabs">
                    <Card className="flex flex-col gap-5 p-5">
                        <div className="flex flex-wrap gap-2">
                            <Button variant="primary">Primary</Button>
                            <Button>Secondary</Button>
                            <Button variant="ghost">Ghost</Button>
                            <Button variant="danger">Danger</Button>
                            <Button variant="primary" loading>Loading</Button>
                            <Button disabled>Disabled</Button>
                            <Button size="sm">Small</Button>
                            <Button size="lg" variant="primary">Large</Button>
                        </div>
                        <div className="flex flex-wrap gap-2">{TONES.map((tn) => <Badge key={tn} tone={tn} dot>{tn}</Badge>)}</div>
                        <Tabs<'a' | 'b' | 'c'> value={tab} onChange={setTab} items={[{ key: 'a', label: 'All', count: 12 }, { key: 'b', label: 'Pending', count: 4 }, { key: 'c', label: 'Done' }]} />
                    </Card>
                </Section>

                <Section id="forms" title="Form kit" description="Field + validation errors from Laravel 422 (click Submit to see server-style errors), async select, money, phone, date/time.">
                    <div className="grid gap-4 lg:grid-cols-2">
                        <FormSection title="Inputs" cols={2}>
                            <Input label="Text" placeholder="Plain text" />
                            <Input label="With error" defaultValue="oops" error="The field is invalid." />
                            <Input label="With hint" hint="Shown below the control" />
                            <Select label="Select" options={[{ value: 'a', label: 'Option A' }, { value: 'b', label: 'Option B' }]} />
                            <MoneyInput label="Amount" value={amount} onChange={setAmount} hint="Emits 1250.50" />
                            <PhoneInput label="Phone" value={phone} onChange={setPhone} />
                            <DateField label="Date" value={date} onChange={setDate} />
                            <TimeField label="Time" value={time} onChange={setTime} />
                            <DateTimeField label="Date and time" value={dt} onChange={setDt} />
                            <div className="sm:col-span-2"><Textarea label="Notes" placeholder="Multi-line" /></div>
                            <Checkbox label="Checkbox" checked={checked} onChange={(e) => setChecked(e.target.checked)} />
                            <div className="flex items-center gap-3 text-sm text-ink"><Switch checked={on} onChange={setOn} label="Switch" /> Switch ({on ? 'on' : 'off'})</div>
                        </FormSection>
                        <div className="flex flex-col gap-4">
                            <FormSection title="Async select + quick create" cols={1}>
                                <AsyncSelect label="Patient" value={patient} onChange={setPatient} loader={demoPatients} footerAction={{ label: '+ Register new patient', onClick: () => setQuick(true) }} />
                            </FormSection>
                            <Form onSubmit={() => void submitDemo()} processing={form.processing} submitLabel="Submit (expect 422)">
                                <FormAlert message={form.formError} />
                                <FormSection title="Server validation" cols={1}>
                                    <Input label="Email" value={form.data.email} onChange={(e) => form.set('email', e.target.value)} error={form.errors.email} />
                                    <Textarea label="Note" value={form.data.note} onChange={(e) => form.set('note', e.target.value)} error={form.errors.note} />
                                </FormSection>
                            </Form>
                        </div>
                    </div>
                </Section>

                <Section id="overlays" title="Toasts, dialogs, sheets, popovers">
                    <Card className="flex flex-wrap gap-2 p-5">
                        <Button onClick={() => toast.success('Saved successfully')}>Success toast</Button>
                        <Button onClick={() => toast.error('Could not save the order')}>Error toast</Button>
                        <Button onClick={() => toast.warning('Shift has been open 14 h')}>Warning</Button>
                        <Button onClick={() => toast.info('Report is ready', { action: { label: 'Open', onClick: () => undefined } })}>Info + action</Button>
                        <Button onClick={() => void toast.promise(new Promise((r) => window.setTimeout(r, 1200)), { loading: 'Saving…', success: 'Saved', error: 'Failed' })}>Optimistic toast</Button>
                        <Button
                            variant="danger"
                            icon={<Trash2 className="size-4" aria-hidden />}
                            onClick={() => void confirm({ title: 'Cancel this order?', description: 'The invoice lines will be voided.', danger: true, confirmLabel: 'Cancel order', reason: { required: true, label: 'Reason for cancelling' } }).then((r) => r.confirmed && toast.success(`Cancelled: ${r.reason}`))}
                        >
                            Confirm with reason
                        </Button>
                        <Button onClick={() => setSheet('right')}>Side sheet</Button>
                        <Button onClick={() => setSheet('bottom')}>Bottom sheet</Button>
                        <Button onClick={() => setSheet('center')}>Dialog</Button>
                        <Button onClick={() => setQuick(true)}>Quick-create patient</Button>
                        <Popover label="Menu example" role="menu" trigger={(p) => <Button {...p}>Menu</Button>}>
                            {({ close }) => (
                                <>
                                    <MenuItem onClick={close}>Edit</MenuItem>
                                    <MenuItem onClick={close}>Duplicate</MenuItem>
                                    <MenuItem danger onClick={close}>Delete</MenuItem>
                                </>
                            )}
                        </Popover>
                    </Card>
                </Section>

                <Section id="states" title="Table, empty, loading">
                    <div className="grid gap-4 lg:grid-cols-2">
                        <Card className="overflow-hidden">
                            <CardHeader title="Basic table" description="Simple Table for small static data" />
                            <Table columns={[{ key: 'a', header: 'Test', cell: (r: { n: string; p: number }) => r.n }, { key: 'b', header: 'Price', align: 'right', cell: (r) => formatMoney(r.p) }]} rows={[{ n: 'CBC', p: 600 }, { n: 'HbA1c', p: 1200 }]} rowKey={(r) => r.n} caption="Sample prices" />
                        </Card>
                        <Card><EmptyState icon={Inbox} title="Empty state" description="Explain what appears here and how to add the first item." action={<Button variant="primary">Add item</Button>} /></Card>
                        <Card className="flex flex-col gap-2 p-5"><p className="text-[13px] font-medium text-ink-2">Skeleton</p><Skeleton className="h-4 w-1/2" /><Skeleton className="h-4 w-full" /><Skeleton className="h-4 w-3/4" /></Card>
                        <Card className="flex items-center gap-3 p-5 text-sm text-ink-2"><Bell className="size-4" aria-hidden /> Notifications bell lives in the header (polls the unread count).</Card>
                    </div>
                </Section>

                <Section id="perm" title="Permissions and i18n">
                    <Card className="flex flex-col gap-3 p-5 text-sm text-ink-2">
                        <p>can(&apos;orders.create&apos;): <b data-testid="perm-orders-create">{String(can('orders.create'))}</b> · can(&apos;users.create&apos;): <b>{String(can('users.create'))}</b></p>
                        <Can perm="__never__" fallback={<p className="text-ink-3">&lt;Can&gt; hid a control for a permission you do not hold.</p>}><Button>Hidden</Button></Can>
                        <p>t(&apos;filters.button&apos;) = <b>{t('filters.button')}</b> · locale <b>{locale}</b> · <span className="ltr-iso">MRN-1007</span></p>
                    </Card>
                </Section>

                <Section id="print" title="Print kit" description="PrintButton + PrintHeader. DataList above prints its own table; this block shows a generic page print.">
                    <Card className="flex flex-col gap-3 p-5">
                        <PrintHeader title="Kit print sample" filters={[{ label: 'Status', value: 'Completed' }]} />
                        <div className="flex items-center gap-3"><PrintButton title="Kit print sample" columns={4} /><span className="text-[13px] text-ink-3">Opens the browser print dialog with an A4 page box and 12 mm margins.</span></div>
                    </Card>
                </Section>
            </div>

            <Sheet open={sheet === 'right'} onClose={() => setSheet(null)} title="Side sheet" description="Slides in from the end edge (left in RTL)." footer={<Button variant="primary" onClick={() => setSheet(null)}>Done</Button>}><p className="text-sm text-ink-2">Focus is trapped; Escape closes.</p></Sheet>
            <Sheet open={sheet === 'bottom'} onClose={() => setSheet(null)} placement="bottom" title="Bottom sheet"><p className="text-sm text-ink-2">Used for the filter panel on phones.</p></Sheet>
            <Sheet open={sheet === 'center'} onClose={() => setSheet(null)} placement="center" title="Dialog" footer={<Button onClick={() => setSheet(null)}>Close</Button>}><p className="text-sm text-ink-2">Centered modal dialog.</p></Sheet>
            <PatientQuickCreateSheet open={quick} onClose={() => setQuick(false)} onCreated={(p) => { setPatient(toOption(p)); toast.success(`Selected ${p.name}`); }} />
        </AppLayout>
    );
}
