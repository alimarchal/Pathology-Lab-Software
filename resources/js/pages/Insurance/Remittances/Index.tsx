import { useEffect, useMemo, useState } from 'react';
import { ListChecks, Plus, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Button, Input, Select, Sheet, Textarea } from '@/components/ui';
import { Day, Money, StatusBadge } from '@/components/insurance/kit';
import { amount, useAct } from '@/lib/insurance';
import { useFlatList } from '@/lib/listController';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';
import { api } from '@/lib/http';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Rem { id: string; remittance_no: string; received_on: string; method: string; reference: string; amount: string; allocated_amount: string; unapplied_amount: string; status: string; insurer: string; insurer_id: string }
interface Open { id: string; claim_no: string; service_date: string; status: string; billed_amount: string; approved_amount: string | null; outstanding: string; patient: string }
const KEYS = ['insurer_id'];
const ONLY = ['remittances', 'filters'];
const cents = (v: string) => Math.round((Number(v) || 0) * 100);

export default function RemittancesIndex({ remittances, insurers, bank_accounts }: { remittances: Paginated<Rem>; insurers: Array<{ id: string; name: string }>; bank_accounts: Array<{ id: string; name: string }> }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const post = can('claims.post_remittance');
    const list = useFlatList(KEYS, ONLY);
    const { act, busy, errors } = useAct();
    const [mode, setMode] = useState<null | { kind: 'new' } | { kind: 'apply'; rem: Rem }>(null);
    const [f, setF] = useState({ insurer_id: '', received_on: new Date().toISOString().slice(0, 10), method: 'bank_transfer', bank_account_id: '', reference: '', amount: '', notes: '' });
    const [open, setOpen] = useState<Open[]>([]);
    const [alloc, setAlloc] = useState<Record<string, { amount: string; shortfall: string }>>({});
    const [voiding, setVoiding] = useState<Rem | null>(null);
    const [why, setWhy] = useState('');
    const insurerId = mode?.kind === 'apply' ? mode.rem.insurer_id : f.insurer_id;

    useEffect(() => {
        setOpen([]);
        setAlloc({});
        if (!mode || !insurerId) return;
        api.get<{ data: Open[] }>(`/insurance/insurers/${insurerId}/open-claims`).then((r) => setOpen(r.data)).catch(() => setOpen([]));
    }, [mode, insurerId]);

    const available = mode?.kind === 'apply' ? cents(mode.rem.unapplied_amount) : cents(f.amount);
    const used = useMemo(() => Object.values(alloc).reduce((s, a) => s + cents(a.amount), 0), [alloc]);
    const left = available - used;

    /** Oldest claim first, as a bookkeeper would: each claim takes what it is owed until the money runs out. */
    const auto = () => {
        let rest = available;
        const next: typeof alloc = {};
        for (const c of open) {
            if (rest <= 0) break;
            const take = Math.min(rest, cents(c.outstanding));
            next[c.id] = { amount: (take / 100).toFixed(2), shortfall: '' };
            rest -= take;
        }
        setAlloc(next);
    };
    const allocations = Object.entries(alloc).filter(([, a]) => cents(a.amount) > 0).map(([claim_id, a]) => ({ claim_id, amount: a.amount, shortfall: a.shortfall || undefined }));

    const save = async () => {
        if (!mode) return;
        const ok = mode.kind === 'new'
            ? await act('post', '/insurance/remittances', { ...f, bank_account_id: f.bank_account_id || null, notes: f.notes || null, allocations })
            : await act('post', `/insurance/remittances/${mode.rem.id}/apply`, { allocations });
        if (ok) { setMode(null); setF({ ...f, reference: '', amount: '', notes: '' }); }
    };
    const doVoid = async () => { if (voiding && (await act('post', `/insurance/remittances/${voiding.id}/void`, { reason: why }))) { setVoiding(null); setWhy(''); } };
    const filters: FilterDef[] = [{ key: 'insurer_id', type: 'select', label: t('ins.insurer'), options: insurers.map((i) => ({ value: i.id, label: i.name })) }];
    const columns: DataListColumn<Rem>[] = [
        { key: 'no', header: t('ins.rem.no'), required: true, card: 'title', cell: (r) => <bdi dir="ltr" className="font-medium whitespace-nowrap">{r.remittance_no}</bdi>, value: (r) => r.remittance_no },
        { key: 'i', header: t('ins.insurer'), card: 'subtitle', cell: (r) => r.insurer },
        { key: 'ref', header: t('ins.rem.ref'), cell: (r) => r.reference },
        { key: 'd', header: t('ins.rem.date'), cell: (r) => <Day v={r.received_on} />, value: (r) => formatDate(r.received_on) },
        { key: 'm', header: t('ins.rem.method'), show: 'xl', cell: (r) => t(`ins.rem.m.${r.method}` as MessageKey) },
        { key: 'a', header: t('ins.rem.amount'), align: 'end', cell: (r) => <Money v={r.amount} />, value: (r) => amount(r.amount) },
        { key: 'u', header: t('ins.rem.unapplied'), align: 'end', cell: (r) => (Number(r.unapplied_amount) > 0 ? <Money v={r.unapplied_amount} strong /> : '-'), value: (r) => amount(r.unapplied_amount) },
        { key: 'st', header: t('ins.status'), card: 'badge', cell: (r) => <Badge tone={r.status === 'posted' ? 'success' : 'neutral'} dot>{t(`ins.rem.st.${r.status}` as MessageKey)}</Badge>, value: (r) => t(`ins.rem.st.${r.status}` as MessageKey) },
    ];

    return (
        <AppLayout title={t('ins.rem.title')} actions={post ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setMode({ kind: 'new' })} data-testid="new-remittance">{t('ins.rem.new')}</Button> : undefined}>
            <DataList<Rem>
                id="insurance-remittances" title={t('ins.rem.title')} list={list} rows={remittances.data} meta={remittances} rowKey={(r) => r.id}
                rowActions={(r) => [
                    { key: 'apply', label: t('ins.rem.apply'), icon: <ListChecks className="size-4 text-ink-3" aria-hidden />, hidden: !post || r.status !== 'posted' || Number(r.unapplied_amount) <= 0, onClick: () => setMode({ kind: 'apply', rem: r }) },
                    { key: 'void', label: t('ins.rem.void'), danger: true, icon: <X className="size-4" aria-hidden />, hidden: !can('claims.write_off') || r.status !== 'posted', onClick: () => setVoiding(r) },
                ]}
                filters={filters} columns={columns}
                emptyTitle={t('ins.rem.empty')} emptyDescription={t('ins.rem.lead')}
            />

            <Sheet open={mode !== null} onClose={() => setMode(null)} title={mode?.kind === 'apply' ? t('ins.rem.apply') : t('ins.rem.new')} description={mode?.kind === 'apply' ? mode.rem.remittance_no : t('ins.rem.newHint')} wide placement="right"
                footer={<div className="flex flex-1 flex-wrap items-center justify-end gap-2"><span className={left < 0 ? 'me-auto text-[13px] text-danger' : 'me-auto text-[13px] text-ink-3'} role="status">{left < 0 ? t('ins.rem.over') : t('ins.rem.left', { n: amount(left / 100) })}</span><Button onClick={() => setMode(null)}>{t('ins.cancel')}</Button><Button variant="primary" loading={busy} disabled={left < 0} onClick={() => void save()} data-testid="save-remittance">{t('ins.save')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    {mode?.kind === 'new' ? (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Select label={t('ins.insurer')} required value={f.insurer_id} onChange={(e) => setF({ ...f, insurer_id: e.target.value })} options={[{ value: '', label: t('ins.choose') }, ...insurers.map((i) => ({ value: i.id, label: i.name }))]} error={errors.insurer_id} data-testid="rem-insurer" />
                            <Input label={t('ins.rem.ref')} required hint={t('ins.rem.refHint')} value={f.reference} onChange={(e) => setF({ ...f, reference: e.target.value })} error={errors.reference} />
                            <Input type="number" min={0} step="0.01" label={t('ins.rem.amount')} required value={f.amount} onChange={(e) => setF({ ...f, amount: e.target.value })} error={errors.amount} data-testid="rem-amount" />
                            <Input type="date" label={t('ins.rem.date')} required value={f.received_on} onChange={(e) => setF({ ...f, received_on: e.target.value })} error={errors.received_on} />
                            <Select label={t('ins.rem.method')} value={f.method} onChange={(e) => setF({ ...f, method: e.target.value })} options={['bank_transfer', 'cheque', 'online'].map((k) => ({ value: k, label: t(`ins.rem.m.${k}` as MessageKey) }))} />
                            <Select label={t('ins.rem.bank')} hint={t('ins.rem.bankHint')} value={f.bank_account_id} onChange={(e) => setF({ ...f, bank_account_id: e.target.value })} options={[{ value: '', label: t('ins.rem.defaultBank') }, ...bank_accounts.map((b) => ({ value: b.id, label: b.name }))]} />
                            <Textarea className="sm:col-span-2" label={t('ins.notes')} value={f.notes} onChange={(e) => setF({ ...f, notes: e.target.value })} />
                        </div>
                    ) : null}
                    <div>
                        <div className="mb-2 flex flex-wrap items-center justify-between gap-2"><h3 className="text-[14px] font-semibold">{t('ins.rem.allocate')}</h3><Button size="sm" onClick={auto} disabled={available <= 0 || open.length === 0}>{t('ins.rem.auto')}</Button></div>
                        <p className="mb-2 text-[13px] text-ink-3">{t('ins.rem.allocateHint')}</p>
                        {!insurerId ? <p className="text-[13px] text-ink-3">{t('ins.rem.pickInsurer')}</p> : open.length === 0 ? <p className="text-[13px] text-ink-3">{t('ins.rem.noOpen')}</p> : (
                            <ul className="divide-y divide-line">
                                {open.map((c) => (
                                    <li key={c.id} className="grid gap-2 py-2.5 sm:grid-cols-[1fr_7rem_7rem] sm:items-end">
                                        <span className="min-w-0 text-[14px]"><bdi dir="ltr" className="font-medium whitespace-nowrap">{c.claim_no}</bdi> · {c.patient}<br /><span className="text-[12px] text-ink-3">{t('ins.claim.outstanding')} <Money v={c.outstanding} /> · <StatusBadge status={c.status} /></span></span>
                                        <Input type="number" min={0} step="0.01" label={t('ins.rem.pays')} value={alloc[c.id]?.amount ?? ''} onChange={(e) => setAlloc({ ...alloc, [c.id]: { amount: e.target.value, shortfall: alloc[c.id]?.shortfall ?? '' } })} data-testid={`alloc-${c.claim_no}`} />
                                        <Input type="number" min={0} step="0.01" label={t('ins.rem.short')} value={alloc[c.id]?.shortfall ?? ''} onChange={(e) => setAlloc({ ...alloc, [c.id]: { amount: alloc[c.id]?.amount ?? '', shortfall: e.target.value } })} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </Sheet>
            <Sheet open={voiding !== null} onClose={() => setVoiding(null)} title={t('ins.rem.void')} description={t('ins.rem.voidHint')}
                footer={<div className="flex gap-2"><Button onClick={() => setVoiding(null)}>{t('ins.cancel')}</Button><Button variant="danger" loading={busy} onClick={() => void doVoid()}>{t('ins.rem.void')}</Button></div>}>
                <Input label={t('ins.reason')} required value={why} onChange={(e) => setWhy(e.target.value)} error={errors.reason} />
            </Sheet>
        </AppLayout>
    );
}
