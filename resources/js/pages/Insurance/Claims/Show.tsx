import { useState } from 'react';
import { Link } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Input, Select, Sheet, Textarea } from '@/components/ui';
import { Day, Money, Rows, Section, Stat, StatusBadge, type Col } from '@/components/insurance/kit';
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

    return (
        <AppLayout title={c.claim_no} crumbs={[{ label: t('ins.claims.title'), href: '/insurance/claims' }, { label: c.claim_no }]}>
            <div className="mb-4 flex flex-wrap items-center gap-3">
                <StatusBadge status={s} />
                <span className="text-[14px] text-ink-2">{c.insurer} · {c.patient} <span className="text-ink-3">{c.mrn}</span> · <Link className="text-accent hover:underline" href={`/lab/orders/${c.order_id}`}>{c.order_no}</Link></span>
            </div>
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-5">
                <Stat label={t('ins.claim.billed')} value={<Money v={c.billed_amount} />} />
                <Stat label={t('ins.claim.approved')} value={c.approved_amount === null ? '-' : <Money v={c.approved_amount} />} />
                <Stat label={t('ins.claim.paid')} value={<Money v={c.paid_amount} />} />
                <Stat label={t('ins.claim.writtenOff')} value={<Money v={c.written_off_amount} />} />
                <Stat label={t('ins.claim.outstanding')} value={<Money v={c.outstanding} />} tone={Number(c.outstanding) > 0 ? 'warning' : undefined} />
            </div>

            <div className="no-print mb-6 flex flex-wrap gap-2" data-testid="claim-actions">
                {can('claims.create') && s === 'draft' ? <Button variant="primary" onClick={() => open('ready')} data-testid="act-ready">{t('ins.act.ready')}</Button> : null}
                {can('claims.create') && s === 'ready' ? <Button onClick={() => void post('unready')}>{t('ins.act.unready')}</Button> : null}
                {can('claims.create') && ['draft', 'ready'].includes(s) ? <Button variant="danger" onClick={() => open('cancel')}>{t('ins.act.cancel')}</Button> : null}
                {can('claims.submit') && s === 'submitted' ? <Button onClick={() => open('ack')} data-testid="act-ack">{t('ins.act.ack')}</Button> : null}
                {can('claims.submit') && ['submitted', 'acknowledged'].includes(s) ? <Button onClick={() => void post('review')}>{t('ins.act.review')}</Button> : null}
                {can('claims.submit') && ['submitted', 'acknowledged', 'under_review', 'appealed', 'resubmitted'].includes(s) ? <Button variant="primary" onClick={() => open('decide')} data-testid="act-decide">{t('ins.act.decide')}</Button> : null}
                {can('claims.submit') && ['rejected', 'partially_approved', 'partially_paid', 'paid'].includes(s) ? <Button onClick={() => open('appeal')} data-testid="act-appeal">{t('ins.act.appeal')}</Button> : null}
                {can('claims.submit') && ['rejected', 'partially_approved'].includes(s) ? <Button onClick={() => open('resubmit')} data-testid="act-resubmit">{t('ins.act.resubmit')}</Button> : null}
                {can('claims.write_off') && decided && Number(c.outstanding) > 0 ? <Button onClick={() => open('writeoff')} data-testid="act-writeoff">{t('ins.act.writeoff')}</Button> : null}
                {can('claims.create') && ['paid', 'partially_approved', 'rejected', 'partially_paid'].includes(s) && Number(c.outstanding) === 0 ? <Button onClick={() => void post('close')}>{t('ins.act.close')}</Button> : null}
                <Button variant="ghost" onClick={() => window.print()}>{t('ins.print')}</Button>
            </div>

            <Section title={t('ins.claim.details')}>
                <dl className="grid gap-x-6 gap-y-2 text-[14px] sm:grid-cols-2 lg:grid-cols-4">
                    <div><dt className="text-[12px] text-ink-3">{t('ins.cov.member')}</dt><dd><bdi dir="ltr">{c.member_no}</bdi></dd></div>
                    <div><dt className="text-[12px] text-ink-3">{t('ins.cov.policy')}</dt><dd><bdi dir="ltr">{c.policy_no}</bdi></dd></div>
                    <div><dt className="text-[12px] text-ink-3">{t('ins.claim.service')}</dt><dd><Day v={c.service_date} /></dd></div>
                    <div><dt className="text-[12px] text-ink-3">{t('ins.claim.fileBy')}</dt><dd><Day v={c.submit_by} /></dd></div>
                    <div><dt className="text-[12px] text-ink-3">{t('ins.claim.patientCopay')}</dt><dd><Money v={c.copay_total} /></dd></div>
                    <div><dt className="text-[12px] text-ink-3">{t('ins.claim.preauth')}</dt><dd>{c.preauth_no ? `${c.preauth_no}${c.approval_code ? ` (${c.approval_code})` : ''}` : '-'}</dd></div>
                    <div><dt className="text-[12px] text-ink-3">{t('ins.claim.insurerRef')}</dt><dd>{c.insurer_claim_ref ?? '-'}</dd></div>
                </dl>
            </Section>
            <Section title={t('ins.claim.lines')}><Rows cols={lcols} rows={lines} rowKey={(l) => l.id} label={t('ins.claim.lines')} /></Section>
            {payments.length > 0 ? <Section title={t('ins.claim.payments')}><Rows cols={pcols} rows={payments} rowKey={(p) => p.remittance_no} label={t('ins.claim.payments')} /></Section> : null}
            {write_offs.length > 0 ? (
                <Section title={t('ins.claim.writeoffs')}>
                    <ul className="space-y-1 text-[14px]">{write_offs.map((w, i) => <li key={i}>{t(`ins.wo.${w.kind}` as MessageKey)} · <Money v={w.amount} /> · {w.reason} · {w.approved_by} · {formatDate(w.created_at)}</li>)}</ul>
                </Section>
            ) : null}
            <Section title={t('ins.claim.history')}>
                <ol className="space-y-2 text-[14px]">
                    {events.map((e, i) => (
                        <li key={i} className="flex flex-wrap gap-x-2"><span className="text-ink-3">{formatDate(e.created_at, true)}</span><span className="font-medium">{e.to_status ? t(`ins.status.${e.to_status}` as MessageKey) : e.event}</span><span className="text-ink-2">{e.by}{e.reason_code ? ` · ${e.reason_code}` : ''}{e.note ? ` · ${e.note}` : ''}</span></li>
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
