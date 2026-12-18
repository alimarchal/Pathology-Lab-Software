import { useEffect, useMemo, useState } from 'react';
import { Landmark, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, EmptyState, Input, Select, Sheet, Textarea } from '@/components/ui';
import { Day, FilterPanel, HeaderAction, Money, Pager, Rows, Section, StatusBadge, type Col } from '@/components/insurance/kit';
import { amount, useAct, type Paginated } from '@/lib/insurance';
import { api } from '@/lib/http';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Rem { id: string; remittance_no: string; received_on: string; method: string; reference: string; amount: string; allocated_amount: string; unapplied_amount: string; status: string; insurer: string; insurer_id: string }
interface Open { id: string; claim_no: string; service_date: string; status: string; billed_amount: string; approved_amount: string | null; outstanding: string; patient: string }
const cents = (v: string) => Math.round((Number(v) || 0) * 100);

export default function RemittancesIndex({ remittances, filters, insurers, bank_accounts }: { remittances: Paginated<Rem>; filters: Record<string, string>; insurers: Array<{ id: string; name: string }>; bank_accounts: Array<{ id: string; name: string }> }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const post = can('claims.post_remittance');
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
    const active = ['insurer_id'].filter((k) => filters[k]).length;

    const cols: Col<Rem>[] = [
        { key: 'no', header: t('ins.rem.no'), primary: true, cell: (r) => <bdi dir="ltr" className="font-medium">{r.remittance_no}</bdi> },
        { key: 'i', header: t('ins.insurer'), cell: (r) => r.insurer },
        { key: 'ref', header: t('ins.rem.ref'), cell: (r) => r.reference },
        { key: 'd', header: t('ins.rem.date'), cell: (r) => <Day v={r.received_on} /> },
        { key: 'a', header: t('ins.rem.amount'), end: true, cell: (r) => <Money v={r.amount} /> },
        { key: 'u', header: t('ins.rem.unapplied'), end: true, cell: (r) => <Money v={r.unapplied_amount} /> },
        { key: 'st', header: t('ins.status'), cell: (r) => (
            <span className="inline-flex flex-wrap items-center gap-2"><Badge tone={r.status === 'posted' ? 'success' : 'neutral'} dot>{t(`ins.rem.st.${r.status}` as MessageKey)}</Badge>
                {post && r.status === 'posted' && Number(r.unapplied_amount) > 0 ? <Button size="sm" onClick={() => setMode({ kind: 'apply', rem: r })} data-testid={`apply-${r.remittance_no}`}>{t('ins.rem.apply')}</Button> : null}
                {can('claims.write_off') && r.status === 'posted' ? <Button size="sm" variant="ghost" onClick={() => setVoiding(r)}>{t('ins.rem.void')}</Button> : null}
            </span>) },
    ];

    return (
        <AppLayout title={t('ins.rem.title')} wide actions={post ? <HeaderAction label={t('ins.rem.new')} icon={<Plus className="size-4" aria-hidden />} onClick={() => setMode({ kind: 'new' })} data-testid="new-remittance" /> : undefined}>
            <p className="mb-4 max-w-3xl text-[15px] text-ink-2">{t('ins.rem.lead')}</p>
            <FilterPanel url="/insurance/remittances" values={filters} active={active}>
                {(set, v) => <Select label={t('ins.insurer')} value={v.insurer_id ?? ''} onChange={(e) => set('insurer_id', e.target.value)} options={[{ value: '', label: t('ins.all') }, ...insurers.map((i) => ({ value: i.id, label: i.name }))]} />}
            </FilterPanel>
            <Section title={t('ins.rem.title')}>
                {remittances.data.length === 0 ? <EmptyState icon={Landmark} title={t('ins.rem.empty')} description={t('ins.rem.emptyHint')} /> : <Rows cols={cols} rows={remittances.data} rowKey={(r) => r.id} label={t('ins.rem.title')} />}
                <Pager page={remittances} url="/insurance/remittances" query={filters} />
            </Section>

            <Sheet open={mode !== null} onClose={() => setMode(null)} title={mode?.kind === 'apply' ? t('ins.rem.apply') : t('ins.rem.new')} description={mode?.kind === 'apply' ? mode.rem.remittance_no : t('ins.rem.newHint')} wide placement="right"
                footer={<div className="flex flex-wrap items-center gap-3"><Button variant="primary" loading={busy} disabled={left < 0} onClick={() => void save()} data-testid="save-remittance">{t('ins.save')}</Button><Button onClick={() => setMode(null)}>{t('ins.cancel')}</Button><span className={left < 0 ? 'text-[13px] text-danger' : 'text-[13px] text-ink-3'} role="status">{left < 0 ? t('ins.rem.over') : t('ins.rem.left', { n: amount(left / 100) })}</span></div>}>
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
                                        <span className="min-w-0 text-[14px]"><bdi dir="ltr" className="font-medium">{c.claim_no}</bdi> · {c.patient}<br /><span className="text-[12px] text-ink-3">{t('ins.claim.outstanding')} <Money v={c.outstanding} /> · <StatusBadge status={c.status} /></span></span>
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
                footer={<div className="flex gap-2"><Button variant="danger" loading={busy} onClick={() => void doVoid()}>{t('ins.rem.void')}</Button><Button onClick={() => setVoiding(null)}>{t('ins.cancel')}</Button></div>}>
                <Input label={t('ins.reason')} required value={why} onChange={(e) => setWhy(e.target.value)} error={errors.reason} />
            </Sheet>
        </AppLayout>
    );
}
