import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import { Banknote, CalendarClock, MessageCircle } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { DateField, FormAlert, MoneyInput, useApiForm } from '@/components/form';
import { Badge, Button, Input, Select, Sheet, Skeleton, useToast } from '@/components/ui';
import { OpenShiftSheet } from '@/components/counter/ShiftBits';
import { api, HttpError } from '@/lib/http';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { methodLabel, reasonText, useMoney } from '@/lib/counter';
import { usePermission } from '@/lib/permissions';
import { PAYMENT_METHODS } from '@/types/counter';
import type { Paginated } from '@/types/shared';

interface Row { patient_id: string; name: string; mrn: string; phone?: string | null; invoices: number; balance: string; due_date: string; promised_date: string | null; reminded_at: string | null }
interface Sum { count: number; amount: string }
interface Detail {
    balance: string;
    invoices: Array<{ id: string; invoice_no: string; issued_at: string; balance: string }>;
    history: Array<{ id: string; kind: 'promise' | 'reminder' | 'note'; promised_date: string | null; note: string | null; by: string | null; at: string }>;
}
const ONLY = ['dues', 'totals', 'filters'];
const DEFAULTS = { sort: '-balance' };
const VIEWS = ['collect', 'overdue', 'promised', 'broken'] as const;
const today = () => new Date().toLocaleDateString('en-CA');

/** Who owes how much, one row per patient: take the money, note when they will pay, or remind them. */
export default function Dues({ dues, totals }: { dues: Paginated<Row>; totals: Record<'all' | 'overdue' | 'promised' | 'broken', Sum> }) {
    const { t, locale } = useI18n();
    const { can } = usePermission();
    const money = useMoney();
    const toast = useToast();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [paying, setPaying] = useState<Row | null>(null);
    const [noting, setNoting] = useState<Row | null>(null);
    const take = can('payments.create');
    const view = list.query.filters.view ?? 'all';
    const reload = () => router.reload({ only: ONLY });

    const remind = async (r: Row) => {
        const tab = window.open('', '_blank'); // opened inside the click, or the browser blocks it
        try {
            const res = await api.post<{ data: { sent: boolean; link: string | null } }>(`/lab/dues/${r.patient_id}/remind`, { locale });
            if (res.data.link && tab) {
                tab.opener = null;
                tab.location.href = res.data.link;
            } else tab?.close();
            toast.success(t(res.data.sent ? 'due.remindSent' : 'due.remindOpen'));
            reload();
        } catch (e) {
            tab?.close();
            toast.error(e instanceof HttpError ? reasonText(e.reason, e.message) : t('common.error'));
        }
    };

    const filters: FilterDef[] = [
        { key: 'q', type: 'text', label: t('due.search') },
        { key: 'view', type: 'select', label: t('due.view'), options: VIEWS.map((v) => ({ value: v, label: t(`due.v.${v}`) })) },
    ];
    const broken = (r: Row) => r.promised_date !== null && r.promised_date < today();
    const columns: DataListColumn<Row>[] = [
        { key: 'patient', header: t('cn.order.patient'), sortKey: 'name', required: true, card: 'title', cell: (r) => <span><span className="font-medium">{r.name}</span> <span className="ltr-iso text-ink-3">{r.mrn}</span></span>, value: (r) => `${r.name} ${r.mrn}` },
        { key: 'phone', header: t('due.phone'), show: 'lg', cell: (r) => (r.phone ? <a href={`tel:${r.phone}`} className="ltr-iso text-accent hover:underline" onClick={(e) => e.stopPropagation()}>{r.phone}</a> : ''), value: (r) => r.phone ?? '' },
        { key: 'invoices', header: t('due.invoices'), align: 'end', show: 'lg', cell: (r) => r.invoices, value: (r) => r.invoices },
        { key: 'since', header: t('due.since'), sortKey: 'due_date', cell: (r) => <span className={cn('whitespace-nowrap', r.due_date < today() && 'text-danger')}>{formatDate(r.due_date)}</span>, value: (r) => formatDate(r.due_date) },
        { key: 'promise', header: t('due.promise'), card: 'badge', cell: (r) => (r.promised_date ? <Badge tone={broken(r) ? 'danger' : 'accent'}>{formatDate(r.promised_date)}</Badge> : ''), value: (r) => (r.promised_date ? formatDate(r.promised_date) : '') },
        { key: 'reminded', header: t('due.reminded'), show: 'xl', cell: (r) => (r.reminded_at ? formatDate(r.reminded_at) : ''), value: (r) => (r.reminded_at ? formatDate(r.reminded_at) : '') },
        { key: 'balance', header: t('due.balance'), sortKey: 'balance', align: 'end', required: true, cell: (r) => <span className="font-semibold tabular-nums">{money(r.balance)}</span>, value: (r) => r.balance },
    ];
    const tile = (key: 'all' | 'overdue' | 'promised' | 'broken', label: string, warn = false) => (
        <button type="button" aria-pressed={view === key} onClick={() => { const { view: _, ...rest } = list.query.filters; list.setFilters(key === 'all' ? rest : { ...rest, view: key }); }} className={cn('min-w-0 px-4 py-3 text-start transition hover:bg-hover sm:px-5', view === key && 'bg-accent-soft')} data-testid={`due-${key}`}>
            <span className="block truncate text-[12.5px] text-ink-3">{label}</span>
            <span className={cn('mt-0.5 block text-[18px] font-semibold whitespace-nowrap tabular-nums', warn && totals[key].count > 0 ? 'text-danger' : 'text-ink')}>{money(totals[key].amount)}</span>
            <span className="block text-[12px] text-ink-3">{t('due.patients', { n: totals[key].count })}</span>
        </button>
    );

    return (
        <AppLayout title={t('due.title')}>
            <div className="no-print mb-4 grid grid-cols-2 divide-line overflow-hidden rounded-2xl bg-surface shadow-[var(--shadow-sm)] ring-1 ring-line max-lg:divide-y lg:grid-cols-4 lg:divide-x rtl:lg:divide-x-reverse">
                {tile('all', t('due.total'))}{tile('overdue', t('due.overdue'), true)}{tile('promised', t('due.promised'))}{tile('broken', t('due.broken'), true)}
            </div>
            <DataList<Row>
                id="dues" title={t('due.title')} list={list} rows={dues.data} meta={dues} rowKey={(r) => r.patient_id} onRowClick={(r) => (take ? setPaying(r) : setNoting(r))}
                rowActions={(r) => [
                    { key: 'pay', label: t('due.collect'), icon: <Banknote className="size-4 text-ink-3" aria-hidden />, onClick: () => setPaying(r), hidden: !take },
                    { key: 'note', label: t('due.followUp'), icon: <CalendarClock className="size-4 text-ink-3" aria-hidden />, onClick: () => setNoting(r) },
                    { key: 'remind', label: t('due.remind'), icon: <MessageCircle className="size-4 text-ink-3" aria-hidden />, onClick: () => void remind(r), hidden: !take || r.phone === null },
                ]}
                searchKey="q" searchPlaceholder={t('due.search')} quickKey="view" filters={filters} columns={columns} emptyTitle={t('due.empty')} noServerPdf
            />
            {paying ? <CollectSheet row={paying} onClose={() => setPaying(null)} onDone={reload} /> : null}
            {noting ? <FollowUpSheet row={noting} readOnly={!take} onClose={() => setNoting(null)} onDone={reload} /> : null}
        </AppLayout>
    );
}

function useDetail(id: string): Detail | null {
    const [d, setD] = useState<Detail | null>(null);
    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: Detail }>(`/lab/dues/${id}`, undefined, ac.signal).then((r) => setD(r.data)).catch(() => undefined);
        return () => ac.abort();
    }, [id]);
    return d;
}

function CollectSheet({ row, onClose, onDone }: { row: Row; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const detail = useDetail(row.patient_id);
    const form = useApiForm({ amount: row.balance, method: 'cash', reference: '' });
    const [shiftOpen, setShiftOpen] = useState(false);
    const save = async () => {
        try {
            await form.submit('POST', `/lab/dues/${row.patient_id}/collect`, { amount: Number(form.data.amount), reference: form.data.reference || null });
            toast.success(t('cn.pay.recorded'));
            onDone();
            onClose();
        } catch {
            /* shown in the form */
        }
    };
    return (
        <>
            <Sheet open={!shiftOpen} onClose={onClose} title={t('due.collectTitle', { name: row.name })} description={t('cn.pay.due', { amount: money(row.balance) })}
                footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} icon={<Banknote className="size-4" aria-hidden />} onClick={() => void save()} data-testid="due-save">{t('due.collect')}</Button></>}>
                <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                    <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                    {form.reason === 'shift_required' ? <Button onClick={() => setShiftOpen(true)}>{t('cn.shift.open')}</Button> : null}
                    <MoneyInput label={t('cn.pay.amount')} value={form.data.amount} onChange={(v) => form.set('amount', v)} error={form.errors.amount} data-autofocus />
                    <Select label={t('cn.pay.method')} value={form.data.method} onChange={(e) => form.set('method', e.target.value)} options={PAYMENT_METHODS.map((m) => ({ value: m, label: methodLabel(m) }))} error={form.errors.method} />
                    {form.data.method !== 'cash' ? <Input label={t('cn.pay.reference')} value={form.data.reference} onChange={(e) => form.set('reference', e.target.value)} error={form.errors.reference} /> : null}
                    <div className="col-span-full">
                        {detail === null ? <Skeleton className="h-16 w-full" /> : (
                            <ul className="divide-y divide-line rounded-xl border border-line text-[13.5px]">
                                {detail.invoices.map((i) => <li key={i.id} className="flex items-center gap-3 px-3 py-2"><span className="ltr-iso min-w-0 flex-1 truncate">{i.invoice_no}</span><span className="text-ink-3">{formatDate(i.issued_at)}</span><span className="tabular-nums">{money(i.balance)}</span></li>)}
                            </ul>
                        )}
                        {row.invoices > 1 ? <p className="mt-1.5 text-xs text-ink-3">{t('due.oldest')}</p> : null}
                    </div>
                    <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
                </form>
            </Sheet>
            <OpenShiftSheet open={shiftOpen} onClose={() => setShiftOpen(false)} onOpened={() => { setShiftOpen(false); form.clearErrors(); }} />
        </>
    );
}

function FollowUpSheet({ row, readOnly, onClose, onDone }: { row: Row; readOnly: boolean; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const money = useMoney();
    const detail = useDetail(row.patient_id);
    const form = useApiForm({ promised_date: '', note: '' });
    const save = async () => {
        try {
            await form.submit('POST', `/lab/dues/${row.patient_id}/follow-up`, { kind: form.data.promised_date ? 'promise' : 'note', promised_date: form.data.promised_date || null, note: form.data.note || null });
            toast.success(t('due.saved'));
            onDone();
            onClose();
        } catch {
            /* shown in the form */
        }
    };
    return (
        <Sheet open onClose={onClose} title={row.name} description={t('cn.pay.due', { amount: money(row.balance) })}
            footer={<><Button onClick={onClose}>{t(readOnly ? 'common.close' : 'common.cancel')}</Button>{readOnly ? null : <Button variant="primary" loading={form.processing} disabled={!form.data.promised_date && !form.data.note.trim()} onClick={() => void save()} data-testid="due-note-save">{t('common.save')}</Button>}</>}>
            <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError ? reasonText(form.reason, form.formError) : null} />
                {readOnly ? null : (
                    <>
                        <DateField label={t('due.when')} min={today()} value={form.data.promised_date} onChange={(v) => form.set('promised_date', v)} error={form.errors.promised_date} />
                        <Input label={t('dsc.note')} value={form.data.note} maxLength={300} onChange={(e) => form.set('note', e.target.value)} error={form.errors.note} />
                    </>
                )}
                <section className="col-span-full">
                    <h3 className="mb-1.5 text-[13px] font-semibold text-ink">{t('due.history')}</h3>
                    {detail === null ? <Skeleton className="h-12 w-full" /> : detail.history.length === 0 ? <p className="text-[13px] text-ink-3">{t('due.noHistory')}</p> : (
                        <ul className="divide-y divide-line text-[13px]">
                            {detail.history.map((h) => (
                                <li key={h.id} className="flex flex-wrap items-baseline gap-x-2 py-1.5"><span className="font-medium text-ink">{t(`due.k.${h.kind}`)}{h.promised_date ? ` ${formatDate(h.promised_date)}` : ''}</span>{h.note ? <span className="text-ink-2">{h.note}</span> : null}<span className="ms-auto text-ink-3">{h.by} · {formatDate(h.at)}</span></li>
                            ))}
                        </ul>
                    )}
                </section>
                <button type="submit" className="hidden" tabIndex={-1} aria-hidden />
            </form>
        </Sheet>
    );
}
