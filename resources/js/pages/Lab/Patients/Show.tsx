import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { AlertTriangle, CircleDollarSign, FileText, GitMerge, ListChecks, Pencil, Plus, Receipt } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, EmptyState, Sheet, useToast } from '@/components/ui';
import { AsyncSelect, FormAlert, patientLoader, useApiForm, type AsyncOption } from '@/components/form';
import { FlagBadges, KeyValue, SectionTitle } from '@/components/counter/CounterBits';
import { PrintButton, PrintHeader } from '@/components/print';
import { Can } from '@/lib/permissions';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { ageLabel, useMoney } from '@/lib/counter';
import type { PatientDetail, PatientSummary, TimelineEvent } from '@/types/counter';

const ICON = { order: ListChecks, invoice: Receipt, payment: CircleDollarSign, report: FileText } as const;
const HREF: Record<TimelineEvent['type'], (id: string) => string | null> = {
    order: (id) => `/orders/${id}`, invoice: (id) => `/billing/invoices/${id}`, payment: () => null, report: () => null,
};

export default function PatientShow({ patient, timeline }: { patient: PatientDetail; timeline: TimelineEvent[] }) {
    const { t } = useI18n();
    const money = useMoney();
    const [summary, setSummary] = useState<PatientSummary | null>(null);
    const [mergeOpen, setMergeOpen] = useState(false);

    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: PatientSummary }>(`/lab/patients/${patient.id}/summary`, undefined, ac.signal).then((r) => setSummary(r.data)).catch(() => undefined);
        return () => ac.abort();
    }, [patient.id]);

    const due = summary ? Number(summary.balance_due) : 0;

    return (
        <AppLayout
            title={patient.name}
            actions={
                <div className="no-print flex items-center gap-2">
                    <Can perm="orders.create">
                        <Link href={`/orders/create?patient=${patient.id}`} className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white shadow-sm hover:brightness-110">
                            <Plus className="size-4" aria-hidden />
                            <span className="max-sm:sr-only">{t('cn.order.new')}</span>
                        </Link>
                    </Can>
                </div>
            }
        >
            <PrintHeader title={`${t('cn.patient.sheet')}: ${patient.name}`} />
            <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                <div className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5 sm:p-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0">
                                <h2 className="text-xl font-semibold tracking-tight text-ink">{patient.name}</h2>
                                <p className="mt-0.5 text-[14px] text-ink-3">
                                    <span className="ltr-iso">{patient.mrn}</span> · {patient.sex ? t(`patient.${patient.sex}`) : ''} · {ageLabel(patient.dob)}
                                </p>
                                <div className="mt-2 flex flex-wrap gap-1.5"><FlagBadges vip={patient.is_vip} infectious={patient.is_infectious_risk} pregnant={patient.is_pregnant} />{patient.is_difficult_draw ? <Badge tone="warning">{t('cn.flag.difficult')}</Badge> : null}</div>
                            </div>
                            <div className="no-print flex flex-wrap gap-2">
                                <Can perm="patients.update"><Link href={`/patients/${patient.id}/edit`} className="inline-flex h-9 items-center gap-2 rounded-[10px] bg-surface px-4 text-sm font-medium shadow-sm hover:bg-hover"><Pencil className="size-4" aria-hidden />{t('cn.edit')}</Link></Can>
                                <Can perm="patients.merge"><Button icon={<GitMerge className="size-4" aria-hidden />} onClick={() => setMergeOpen(true)}>{t('cn.patient.merge')}</Button></Can>
                                <PrintButton title={patient.name} />
                            </div>
                        </div>
                        {patient.alert_note ? (
                            <p role="note" className="mt-4 flex items-start gap-2 rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                                {patient.alert_note}
                            </p>
                        ) : null}
                        <dl className="mt-5 grid grid-cols-2 gap-4 sm:grid-cols-3">
                            <KeyValue label={t('patient.phone')}><span className="ltr-iso">{patient.phone}</span></KeyValue>
                            <KeyValue label="CNIC"><span className="ltr-iso">{patient.cnic}</span></KeyValue>
                            <KeyValue label={t('cn.patient.email')}><span className="ltr-iso">{patient.email}</span></KeyValue>
                            <KeyValue label={t('patient.dob')}>{patient.dob ? `${formatDate(patient.dob)}${patient.dob_is_estimated ? ` (${t('cn.patient.estimated')})` : ''}` : ''}</KeyValue>
                            <KeyValue label={t('cn.patient.bloodGroup')}>{patient.blood_group}</KeyValue>
                            <KeyValue label={t('patient.city')}>{patient.city}</KeyValue>
                            <KeyValue label={t('cn.patient.guardian')}>{patient.guardian_name}</KeyValue>
                            <KeyValue className="col-span-2" label={t('cn.patient.address')}>{patient.address}</KeyValue>
                        </dl>
                    </Card>

                    <Card className="p-5 sm:p-6">
                        <SectionTitle>{t('cn.patient.timeline')}</SectionTitle>
                        {timeline.length === 0 ? (
                            <EmptyState icon={ListChecks} title={t('cn.patient.noHistory')} />
                        ) : (
                            <ol className="flex flex-col" data-testid="timeline">
                                {timeline.map((e) => {
                                    const Icon = ICON[e.type];
                                    const href = HREF[e.type](e.id);
                                    const row = (
                                        <>
                                            <span className="grid size-9 shrink-0 place-items-center rounded-full bg-active text-ink-2"><Icon className="size-4" aria-hidden /></span>
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-[14px] font-medium text-ink">{t(`cn.tl.${e.type}`)} <span className="ltr-iso">{e.title}</span></span>
                                                <span className="block text-xs text-ink-3">{formatDate(e.at, true)}</span>
                                            </span>
                                            {e.amount ? <span className="text-[14px] tabular-nums text-ink-2">{money(e.amount)}</span> : null}
                                            <Badge tone="neutral">{e.status}</Badge>
                                        </>
                                    );
                                    return (
                                        <li key={`${e.type}-${e.id}`} className="border-b border-line last:border-0">
                                            {href ? <Link href={href} className="flex items-center gap-3 rounded-lg px-1 py-3 hover:bg-hover">{row}</Link> : <div className="flex items-center gap-3 px-1 py-3">{row}</div>}
                                        </li>
                                    );
                                })}
                            </ol>
                        )}
                    </Card>
                </div>

                <aside className="flex min-w-0 flex-col gap-5">
                    <Card className="p-5 sm:p-6" data-testid="balance-card">
                        <SectionTitle>{t('cn.patient.balance')}</SectionTitle>
                        {summary ? (
                            <>
                                <p className={`text-3xl font-semibold tabular-nums ${due > 0 ? 'text-danger' : 'text-success'}`} data-testid="balance-due">{money(summary.balance_due)}</p>
                                <p className="text-[14px] text-ink-3">{due > 0 ? t('cn.patient.owes') : t('cn.patient.settled')}</p>
                                <dl className="mt-4 grid grid-cols-2 gap-3 text-[14px]">
                                    <KeyValue label={t('cn.patient.billed')}>{money(summary.billed)}</KeyValue>
                                    <KeyValue label={t('cn.patient.paid')}>{money(summary.paid)}</KeyValue>
                                    <KeyValue label={t('cn.patient.orders')}>{summary.order_count}</KeyValue>
                                    <KeyValue label={t('cn.patient.lastVisit')}>{summary.last_order_at ? formatDate(summary.last_order_at) : ''}</KeyValue>
                                </dl>
                                {summary.open_invoices.length > 0 ? (
                                    <ul className="mt-4 flex flex-col gap-1.5">
                                        {summary.open_invoices.map((i) => (
                                            <li key={i.id}>
                                                <Link href={`/billing/invoices/${i.id}`} className="flex items-center justify-between gap-2 rounded-lg bg-surface-2 px-3 py-2 text-[14px] hover:bg-hover">
                                                    <span className="ltr-iso">{i.invoice_no}</span>
                                                    <span className="tabular-nums text-danger">{money(i.balance)}</span>
                                                </Link>
                                            </li>
                                        ))}
                                    </ul>
                                ) : null}
                            </>
                        ) : (
                            <p className="text-[14px] text-ink-3">{t('common.loading')}</p>
                        )}
                    </Card>
                </aside>
            </div>
            <MergeSheet open={mergeOpen} onClose={() => setMergeOpen(false)} patient={patient} />
        </AppLayout>
    );
}

/** Merge THIS patient (the duplicate) into another (the survivor): orders, invoices and payments move; this record is retired. */
function MergeSheet({ open, onClose, patient }: { open: boolean; onClose: () => void; patient: PatientDetail }) {
    const { t } = useI18n();
    const toast = useToast();
    const [survivor, setSurvivor] = useState<AsyncOption | null>(null);
    const form = useApiForm({ survivor_id: '' });
    const go = async () => {
        if (!survivor) return;
        try {
            const res = await form.submit<{ message: string; data: { id: string } }>('POST', `/lab/patients/${patient.id}/merge`, { survivor_id: survivor.value });
            toast.success(res.message);
            router.visit(`/patients/${res.data.id}`);
        } catch {
            /* shown below */
        }
    };
    return (
        <Sheet
            open={open}
            onClose={onClose}
            title={t('cn.merge.title')}
            description={t('cn.merge.desc', { name: patient.name })}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="danger" disabled={!survivor} loading={form.processing} onClick={() => void go()}>{t('cn.merge.confirm')}</Button>
                </>
            }
        >
            <div className="flex flex-col gap-4">
                <FormAlert message={form.formError} />
                <AsyncSelect label={t('cn.merge.survivor')} value={survivor} onChange={setSurvivor} loader={async (q, s) => (await patientLoader(q, s)).filter((o) => o.value !== patient.id)} hint={t('cn.merge.hint')} />
                {survivor ? <p className="rounded-xl bg-warning-soft px-4 py-3 text-[14px] text-warning">{t('cn.merge.warn', { from: patient.name, to: survivor.label })}</p> : null}
            </div>
        </Sheet>
    );
}
