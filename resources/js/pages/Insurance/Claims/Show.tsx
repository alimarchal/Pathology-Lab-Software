import { useState } from 'react';
import { Link } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { RowActions } from '@/components/datalist/RowActions';
import { PrintHeader } from '@/components/print';
import { Badge, Button, Input, Select, Sheet, Stat, Textarea } from '@/components/ui';
import { Day, Facts, Money, Rows, Section, StatusBadge, type Col } from '@/components/insurance/kit';
import { useAct } from '@/lib/insurance';
import { formatDate } from '@/lib/format';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Claim {
    id: string; claim_no: string; status: string; insurer: string; patient: string; mrn: string; member_no: string; policy_no: string; order_id: string; order_no: string; service_date: string; submit_by: string | null;
    billed_amount: string; approved_amount: string | null; paid_amount: string; written_off_amount: string; outstanding: string; insurer_claim_ref: string | null; preauth_no: string | null; approval_code: string | null; copay_total: string; patient_share: string;
}
interface Line { id: string; description: string; billed_amount: string; approved_amount: string | null; rejected_amount: string | null; note: string | null; reason_code: string | null; reason: string | null; preauth_status: string }
interface Ev { event: string; from_status: string | null; to_status: string | null; note: string | null; created_at: string; by: string; reason_code: string | null }
interface Pay { remittance_no: string; reference: string; received_on: string; status: string; amount: string; shortfall_amount: string }
interface WO { kind: string; amount: string; reason: string; created_at: string; approved_by: string }
interface Reason { id: string; code: string; name: string; is_appealable: boolean }
type Dlg = null | 'ready' | 'cancel' | 'ack' | 'decide' | 'appeal' | 'resubmit' | 'writeoff';

export default function ClaimShow({ claim: c, lines, events, payments, write_offs, reasons }: { claim: Claim; lines: Line[]; events: Ev[]; payments: Pay[]; write_offs: WO[]; next: string[]; reasons: Reason[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const { act, busy, errors, setErrors } = useAct();
    const [dlg, setDlg] = useState<Dlg>(null);
    const [f, setF] = useState({ late_reason: '', duplicate_reason: '', reason: '', ref: '', decision: 'approved', denial: '', note: '', kind: 'contractual', amount: '' });
    const [per, setPer] = useState<Record<string, { approved_amount: string; denial_reason_id: string }>>({});
    const url = `/insurance/claims/${c.id}`;
    const s = c.status;
    const open = (d: Dlg) => { setErrors({}); setF((x) => ({ ...x, reason: '', denial: '', note: '' })); setDlg(d); if (d === 'writeoff') setF((x) => ({ ...x, amount: c.outstanding })); if (d === 'decide') setPer(Object.fromEntries(lines.map((l) => [l.id, { approved_amount: l.billed_amount, denial_reason_id: '' }]))); };
    const post = async (path: string, body?: unknown) => { if (await act('post', `${url}/${path}`, body)) setDlg(null); };
    const reasonOpts = [{ value: '', label: t('ins.choose') }, ...reasons.map((r) => ({ value: r.id, label: `${r.code} · ${r.name}` }))];
    const set = (k: string, v: string) => setF((x) => ({ ...x, [k]: v }));
    const waiting = ['submitted', 'acknowledged', 'under_review', 'appealed', 'resubmitted'].includes(s);
    const decided = ['approved', 'partially_approved', 'rejected', 'partially_paid', 'paid'].includes(s);

    const lcols: Col<Line>[] = [
        { key: 'd', header: t('ins.line.item'), primary: true, cell: (l) => l.description },
        { key: 'b', header: t('ins.claim.billed'), end: true, cell: (l) => <Money v={l.billed_amount} /> },
        { key: 'a', header: t('ins.claim.approved'), end: true, cell: (l) => (l.approved_amount === null ? '-' : <Money v={l.approved_amount} />) },
        { key: 'r', header: t('ins.claim.rejected'), end: true, cell: (l) => (l.rejected_amount && Number(l.rejected_amount) > 0 ? <Money v={l.rejected_amount} /> : '-') },
        { key: 'w', header: t('ins.line.reason'), cell: (l) => (l.reason ? `${l.reason_code} · ${l.reason}` : l.preauth_status === 'missing' ? <Badge tone="warning">{t('ins.line.noPreauth')}</Badge> : '-') },
    ];
    const pcols: Col<Pay>[] = [
        { key: 'n', header: t('ins.rem.no'), primary: true, cell: (p) => <bdi dir="ltr">{p.remittance_no}</bdi> },
        { key: 'r', header: t('ins.rem.ref'), cell: (p) => p.reference },
        { key: 'd', header: t('ins.rem.date'), cell: (p) => <Day v={p.received_on} /> },
        { key: 'a', header: t('ins.rem.amount'), end: true, cell: (p) => <Money v={p.amount} /> },
        { key: 's', header: t('ins.rem.short'), end: true, cell: (p) => <Money v={p.shortfall_amount} /> },
    ];

    const wcols: Col<WO>[] = [
        { key: 'k', header: t('ins.kind'), primary: true, cell: (w) => t(`ins.wo.${w.kind}` as MessageKey) },
        { key: 'r', header: t('ins.reason'), cell: (w) => w.reason },
        { key: 'b', header: t('ins.claim.approvedBy'), cell: (w) => w.approved_by },
        { key: 'd', header: t('ins.claim.on'), cell: (w) => <Day v={w.created_at} /> },
        { key: 'a', header: t('ins.rem.amount'), end: true, cell: (w) => <Money v={w.amount} /> },
    ];

    return (
        <AppLayout
            title={c.claim_no}
            subtitle={<span className="flex flex-wrap items-center gap-x-2 gap-y-1"><StatusBadge status={s} /><span>{c.insurer} · {c.patient} · <bdi dir="ltr">{c.mrn}</bdi></span></span>}
            crumbs={[{ label: t('ins.nav.group') }, { label: t('ins.claims.title'), href: '/insurance/claims' }, { label: c.claim_no }]}
            actions={
                <div className="flex items-center gap-2" data-testid="claim-actions">
                    {can('claims.create') && s === 'draft' ? <Button variant="primary" onClick={() => open('ready')} data-testid="act-ready">{t('ins.act.ready')}</Button> : null}
                    {can('claims.submit') && waiting ? <Button variant="primary" onClick={() => open('decide')} data-testid="act-decide">{t('ins.act.decide')}</Button> : null}
                    <RowActions label={t('ins.more')} actions={[
                        { key: 'ack', label: t('ins.act.ack'), hidden: !can('claims.submit') || s !== 'submitted', onClick: () => open('ack') },
                        { key: 'review', label: t('ins.act.review'), hidden: !can('claims.submit') || !['submitted', 'acknowledged'].includes(s), disabled: busy, onClick: () => void post('review') },
                        { key: 'unready', label: t('ins.act.unready'), hidden: !can('claims.create') || s !== 'ready', disabled: busy, onClick: () => void post('unready') },
                        { key: 'appeal', label: t('ins.act.appeal'), hidden: !can('claims.submit') || !['rejected', 'partially_approved', 'partially_paid', 'paid'].includes(s), onClick: () => open('appeal') },
                        { key: 'resubmit', label: t('ins.act.resubmit'), hidden: !can('claims.submit') || !['rejected', 'partially_approved'].includes(s), onClick: () => open('resubmit') },
                        { key: 'close', label: t('ins.act.close'), hidden: !can('claims.create') || !['paid', 'partially_approved', 'rejected', 'partially_paid'].includes(s) || Number(c.outstanding) !== 0, disabled: busy, onClick: () => void post('close') },
                        { key: 'print', label: t('ins.print'), onClick: () => window.print() },
                        { key: 'writeoff', label: t('ins.act.writeoff'), danger: true, hidden: !can('claims.write_off') || !decided || Number(c.outstanding) <= 0, onClick: () => open('writeoff') },
                        { key: 'cancel', label: t('ins.act.cancel'), danger: true, hidden: !can('claims.create') || !['draft', 'ready'].includes(s), onClick: () => open('cancel') },
                    ]} />
                </div>
            }
        >
            <PrintHeader title={`${t('ins.claim.no')} ${c.claim_no}`} filters={[{ label: t('ins.insurer'), value: c.insurer }, { label: t('ins.patient'), value: `${c.patient} ${c.mrn}` }, { label: t('ins.status'), value: t(`ins.status.${s}` as MessageKey) }]} />
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label={t('ins.claim.billed')} value={<Money v={c.billed_amount} />} />
                <Stat label={t('ins.claim.approved')} value={c.approved_amount === null ? '-' : <Money v={c.approved_amount} />} />
                <Stat label={t('ins.claim.paid')} value={<Money v={c.paid_amount} />} />
                <Stat label={t('ins.claim.outstanding')} value={<Money v={c.outstanding} />} />
            </div>

            <Section title={t('ins.claim.details')} padded>
                <Facts items={[
                    { label: t('ins.claim.order'), value: can('orders.view') ? <Link className="text-accent hover:underline" href={`/lab/orders/${c.order_id}`}><bdi dir="ltr">{c.order_no}</bdi></Link> : <bdi dir="ltr">{c.order_no}</bdi> },
                    { label: t('ins.claim.service'), value: <Day v={c.service_date} /> },
                    { label: t('ins.claim.fileBy'), value: <Day v={c.submit_by} /> },
                    { label: t('ins.claim.insurerRef'), value: c.insurer_claim_ref ?? '-' },
                    { label: t('ins.cov.member'), value: <bdi dir="ltr">{c.member_no}</bdi> },
                    { label: t('ins.cov.policy'), value: <bdi dir="ltr">{c.policy_no}</bdi> },
                    { label: t('ins.claim.preauth'), value: c.preauth_no ? <bdi dir="ltr">{c.preauth_no}{c.approval_code ? ` (${c.approval_code})` : ''}</bdi> : '-' },
                    { label: t('ins.claim.patientCopay'), value: <Money v={c.copay_total} /> },
                    ...(Number(c.written_off_amount) > 0 ? [{ label: t('ins.claim.writtenOff'), value: <Money v={c.written_off_amount} /> }] : []),
                ]} />
            </Section>
            <Section title={t('ins.claim.lines')}><Rows cols={lcols} rows={lines} rowKey={(l) => l.id} label={t('ins.claim.lines')} /></Section>
            {payments.length > 0 ? <Section title={t('ins.claim.payments')}><Rows cols={pcols} rows={payments} rowKey={(p) => p.remittance_no} label={t('ins.claim.payments')} /></Section> : null}
            {write_offs.length > 0 ? <Section title={t('ins.claim.writeoffs')}><Rows cols={wcols} rows={write_offs} rowKey={(w) => `${w.created_at}${w.kind}${w.amount}`} label={t('ins.claim.writeoffs')} /></Section> : null}
            <Section title={t('ins.claim.history')} padded>
                <ol className="space-y-2 text-[13px]">
                    {events.map((e, i) => (
                        <li key={i} className="flex flex-wrap gap-x-3"><span className="w-40 shrink-0 text-ink-3">{formatDate(e.created_at, true)}</span><span className="font-medium text-ink">{e.to_status ? t(`ins.status.${e.to_status}` as MessageKey) : e.event}</span><span className="text-ink-2">{[e.by, e.reason_code, e.note].filter(Boolean).join(' · ')}</span></li>
                    ))}
                </ol>
            </Section>

            <Sheet open={dlg === 'ready'} onClose={() => setDlg(null)} title={t('ins.act.ready')} description={t('ins.act.readyHint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void post('ready', { late_reason: f.late_reason || null, duplicate_reason: f.duplicate_reason || null })} data-testid="confirm-ready">{t('ins.act.ready')}</Button><Button onClick={() => setDlg(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Input label={t('ins.act.lateReason')} hint={t('ins.act.lateReasonHint')} value={f.late_reason} onChange={(e) => set('late_reason', e.target.value)} error={errors.late_reason} />
                    <Input label={t('ins.act.dupReason')} hint={t('ins.act.dupReasonHint')} value={f.duplicate_reason} onChange={(e) => set('duplicate_reason', e.target.value)} error={errors.duplicate_reason} />
                </div>
            </Sheet>
            <Sheet open={dlg === 'cancel'} onClose={() => setDlg(null)} title={t('ins.act.cancel')}
                footer={<div className="flex gap-2"><Button variant="danger" loading={busy} onClick={() => void post('cancel', { reason: f.reason })}>{t('ins.act.cancel')}</Button><Button onClick={() => setDlg(null)}>{t('ins.cancel')}</Button></div>}>
                <Input label={t('ins.reason')} required value={f.reason} onChange={(e) => set('reason', e.target.value)} error={errors.reason} />
            </Sheet>
            <Sheet open={dlg === 'ack'} onClose={() => setDlg(null)} title={t('ins.act.ack')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void post('acknowledge', { insurer_claim_ref: f.ref || null })} data-testid="confirm-ack">{t('ins.save')}</Button><Button onClick={() => setDlg(null)}>{t('ins.cancel')}</Button></div>}>
                <Input label={t('ins.claim.insurerRef')} hint={t('ins.claim.insurerRefHint')} value={f.ref} onChange={(e) => set('ref', e.target.value)} error={errors.insurer_claim_ref} />
            </Sheet>
            <Sheet open={dlg === 'decide'} onClose={() => setDlg(null)} title={t('ins.act.decide')} description={t('ins.act.decideHint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} data-testid="confirm-decide" onClick={() => void post('decide', { decision: f.decision, denial_reason_id: f.denial || null, note: f.note || null, lines: f.decision === 'partially_approved' ? Object.fromEntries(Object.entries(per).map(([id, v]) => [id, { approved_amount: v.approved_amount, denial_reason_id: v.denial_reason_id || null }])) : undefined })}>{t('ins.save')}</Button><Button onClick={() => setDlg(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Select label={t('ins.act.decision')} value={f.decision} onChange={(e) => set('decision', e.target.value)} options={['approved', 'partially_approved', 'rejected'].map((k) => ({ value: k, label: t(`ins.status.${k}` as MessageKey) }))} />
                    {f.decision !== 'approved' ? <Select label={t('ins.act.denial')} value={f.denial} onChange={(e) => set('denial', e.target.value)} options={reasonOpts} error={errors.denial_reason_id} /> : null}
                    {f.decision === 'partially_approved' ? lines.map((l) => (
                        <div key={l.id} className="rounded-xl bg-hover p-3">
                            <p className="mb-2 text-[14px] font-medium">{l.description} <span className="text-ink-3">(<Money v={l.billed_amount} />)</span></p>
                            <div className="grid gap-2 sm:grid-cols-2">
                                <Input type="number" min={0} step="0.01" label={t('ins.claim.approved')} value={per[l.id]?.approved_amount ?? ''} onChange={(e) => setPer({ ...per, [l.id]: { approved_amount: e.target.value, denial_reason_id: per[l.id]?.denial_reason_id ?? '' } })} />
                                <Select label={t('ins.line.reason')} value={per[l.id]?.denial_reason_id ?? ''} onChange={(e) => setPer({ ...per, [l.id]: { approved_amount: per[l.id]?.approved_amount ?? '', denial_reason_id: e.target.value } })} options={reasonOpts} />
                            </div>
                        </div>
                    )) : null}
                    <Textarea label={t('ins.notes')} value={f.note} onChange={(e) => set('note', e.target.value)} />
                </div>
            </Sheet>
            {(['appeal', 'resubmit'] as const).map((k) => (
                <Sheet key={k} open={dlg === k} onClose={() => setDlg(null)} title={t(`ins.act.${k}` as MessageKey)} description={t(`ins.act.${k}Hint` as MessageKey)}
                    footer={<div className="flex gap-2"><Button variant="primary" loading={busy} data-testid={`confirm-${k}`} onClick={() => void post(k, k === 'appeal' ? { reason: f.reason, denial_reason_id: f.denial || null } : { note: f.reason, denial_reason_id: f.denial || null })}>{t('ins.save')}</Button><Button onClick={() => setDlg(null)}>{t('ins.cancel')}</Button></div>}>
                    <div className="flex flex-col gap-4">
                        <Textarea label={t('ins.reason')} required value={f.reason} onChange={(e) => set('reason', e.target.value)} error={errors.reason ?? errors.note} />
                        <Select label={t('ins.act.denial')} value={f.denial} onChange={(e) => set('denial', e.target.value)} options={reasonOpts} />
                    </div>
                </Sheet>
            ))}
            <Sheet open={dlg === 'writeoff'} onClose={() => setDlg(null)} title={t('ins.act.writeoff')} description={t('ins.act.writeoffHint')}
                footer={<div className="flex gap-2"><Button variant="danger" loading={busy} data-testid="confirm-writeoff" onClick={() => void post('write-off', { kind: f.kind, amount: f.amount, reason: f.reason, denial_reason_id: f.denial || null })}>{t('ins.act.writeoff')}</Button><Button onClick={() => setDlg(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Select label={t('ins.wo.kind')} value={f.kind} onChange={(e) => set('kind', e.target.value)} options={['contractual', 'short_pay', 'bad_debt'].map((k) => ({ value: k, label: t(`ins.wo.${k}` as MessageKey) }))} error={errors.kind} />
                    <Input type="number" min={0} step="0.01" label={t('ins.rem.amount')} value={f.amount} onChange={(e) => set('amount', e.target.value)} error={errors.amount} />
                    <Input label={t('ins.reason')} required value={f.reason} onChange={(e) => set('reason', e.target.value)} error={errors.reason} />
                </div>
            </Sheet>
        </AppLayout>
    );
}
