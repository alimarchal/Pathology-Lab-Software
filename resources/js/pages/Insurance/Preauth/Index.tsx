import { useEffect, useState } from 'react';
import { ClipboardCheck, Plus, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, EmptyState, Input, Select, Sheet, Textarea, type Tone } from '@/components/ui';
import { AsyncSelect, patientLoader, testLoader, type AsyncOption } from '@/components/form';
import { Day, FilterPanel, HeaderAction, Money, Pager, Rows, Section, type Col } from '@/components/insurance/kit';
import { useAct, type Paginated } from '@/lib/insurance';
import { api } from '@/lib/http';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Row { id: string; preauth_no: string; status: string; requested_at: string; estimated_amount: string | null; approved_amount: string | null; approval_code: string | null; valid_until: string | null; patient: string; mrn: string; member_no: string; insurer: string }
interface Cov { id: string; insurer: string; plan: string; member_no: string; usable: boolean }

const TONE: Record<string, Tone> = { requested: 'warning', approved: 'success', partially_approved: 'warning', rejected: 'danger', expired: 'neutral', cancelled: 'neutral' };
const STATUSES = ['requested', 'approved', 'partially_approved', 'rejected', 'expired', 'cancelled'];

export default function PreauthIndex({ preauths, filters }: { preauths: Paginated<Row>; filters: Record<string, string> }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const manage = can('insurance.preauth');
    const { act, busy, errors } = useAct();
    const [newOpen, setNewOpen] = useState(false);
    const [patient, setPatient] = useState<AsyncOption | null>(null);
    const [covs, setCovs] = useState<Cov[]>([]);
    const [cov, setCov] = useState('');
    const [tests, setTests] = useState<AsyncOption[]>([]);
    const [pickT, setPickT] = useState<AsyncOption | null>(null);
    const [est, setEst] = useState('');
    const [notes, setNotes] = useState('');
    const [decide, setDecide] = useState<Row | null>(null);
    const [d, setD] = useState({ decision: 'approved', approval_code: '', approved_amount: '', valid_until: '', note: '' });

    useEffect(() => {
        setCov('');
        setCovs([]);
        if (!patient) return;
        api.get<{ data: Cov[] }>(`/insurance/patients/${patient.value}/coverages`).then((r) => { setCovs(r.data); const u = r.data.find((c) => c.usable); if (u) setCov(u.id); }).catch(() => setCovs([]));
    }, [patient]);

    const request = async () => {
        const ok = await act('post', '/insurance/preauths', { patient_coverage_id: cov, items: tests.map((x) => ({ type: 'test', id: x.value })), estimated_amount: est || null, notes: notes || null });
        if (ok) { setNewOpen(false); setPatient(null); setTests([]); setEst(''); setNotes(''); }
    };
    const decideNow = async () => {
        if (!decide) return;
        const ok = await act('post', `/insurance/preauths/${decide.id}/decide`, { decision: d.decision, approval_code: d.approval_code || null, approved_amount: d.decision === 'approved' ? d.approved_amount || null : null, valid_until: d.valid_until || null, note: d.note || null });
        if (ok) setDecide(null);
    };
    const active = ['status', 'q'].filter((k) => filters[k]).length;

    const cols: Col<Row>[] = [
        { key: 'no', header: t('ins.pre.no'), primary: true, cell: (r) => <bdi dir="ltr" className="font-medium">{r.preauth_no}</bdi> },
        { key: 'patient', header: t('ins.patient'), cell: (r) => <span>{r.patient} <span className="text-ink-3">{r.mrn}</span></span> },
        { key: 'insurer', header: t('ins.insurer'), cell: (r) => r.insurer },
        { key: 'est', header: t('ins.pre.estimated'), end: true, cell: (r) => <Money v={r.estimated_amount} /> },
        { key: 'app', header: t('ins.pre.approved'), end: true, cell: (r) => (r.approved_amount ? <Money v={r.approved_amount} /> : '-') },
        { key: 'code', header: t('ins.pre.code'), cell: (r) => r.approval_code ?? '-' },
        { key: 'until', header: t('ins.pre.until'), cell: (r) => <Day v={r.valid_until} /> },
        { key: 'st', header: t('ins.status'), cell: (r) => <span className="inline-flex flex-wrap items-center gap-2"><Badge tone={TONE[r.status] ?? 'neutral'} dot>{t(`ins.pre.st.${r.status}` as MessageKey)}</Badge>
            {manage && r.status === 'requested' ? <Button size="sm" onClick={(e) => { e.stopPropagation(); setD({ decision: 'approved', approval_code: '', approved_amount: r.estimated_amount ?? '', valid_until: '', note: '' }); setDecide(r); }} data-testid={`decide-${r.preauth_no}`}>{t('ins.pre.record')}</Button> : null}</span> },
    ];

    return (
        <AppLayout title={t('ins.pre.title')} actions={manage ? <HeaderAction label={t('ins.pre.new')} icon={<Plus className="size-4" aria-hidden />} onClick={() => setNewOpen(true)} data-testid="new-preauth" /> : undefined}>
            <p className="mb-4 max-w-3xl text-[15px] text-ink-2">{t('ins.pre.lead')}</p>
            <FilterPanel url="/insurance/preauths" values={filters as Record<string, string>} active={active}>
                {(set, v) => (<>
                    <Input label={t('ins.search')} value={v.q ?? ''} onChange={(e) => set('q', e.target.value)} />
                    <Select label={t('ins.status')} value={v.status ?? ''} onChange={(e) => set('status', e.target.value)} options={[{ value: '', label: t('ins.all') }, ...STATUSES.map((s) => ({ value: s, label: t(`ins.pre.st.${s}` as MessageKey) }))]} />
                </>)}
            </FilterPanel>
            <Section title={t('ins.pre.title')}>
                {preauths.data.length === 0 ? <EmptyState icon={ClipboardCheck} title={t('ins.pre.empty')} description={t('ins.pre.emptyHint')} /> : <Rows cols={cols} rows={preauths.data} rowKey={(r) => r.id} label={t('ins.pre.title')} />}
                <Pager page={preauths} url="/insurance/preauths" query={filters} />
            </Section>

            <Sheet open={newOpen} onClose={() => setNewOpen(false)} title={t('ins.pre.new')} description={t('ins.pre.newHint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} disabled={!cov || tests.length === 0} onClick={() => void request()} data-testid="save-preauth">{t('ins.pre.send')}</Button><Button onClick={() => setNewOpen(false)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <AsyncSelect label={t('ins.patient')} value={patient} onChange={setPatient} loader={patientLoader} placeholder={t('ins.patient.search')} />
                    {patient ? (covs.length === 0 ? <p className="text-[13px] text-warning">{t('ins.cov.none')}</p> : <Select label={t('ins.cov.title')} value={cov} onChange={(e) => setCov(e.target.value)} options={covs.map((c) => ({ value: c.id, label: `${c.insurer} · ${c.plan} · ${c.member_no}${c.usable ? '' : ` (${t('ins.cov.notUsable')})`}` }))} error={errors.patient_coverage_id} />) : null}
                    <AsyncSelect label={t('ins.pre.tests')} value={pickT} onChange={(o) => { if (o) { setTests((x) => (x.some((y) => y.value === o.value) ? x : [...x, o])); } setPickT(null); }} loader={testLoader} placeholder={t('ins.rules.search')} error={errors.items} />
                    <ul className="flex flex-wrap gap-2">{tests.map((x) => <li key={x.value}><Badge>{x.label}<button type="button" className="ms-1.5" aria-label={t('ins.remove')} onClick={() => setTests(tests.filter((y) => y.value !== x.value))}><X className="size-3" aria-hidden /></button></Badge></li>)}</ul>
                    <Input type="number" min={0} label={t('ins.pre.estimated')} hint={t('ins.pre.estimatedHint')} value={est} onChange={(e) => setEst(e.target.value)} error={errors.estimated_amount} />
                    <Textarea label={t('ins.notes')} value={notes} onChange={(e) => setNotes(e.target.value)} />
                </div>
            </Sheet>

            <Sheet open={decide !== null} onClose={() => setDecide(null)} title={t('ins.pre.record')} description={decide?.preauth_no}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void decideNow()} data-testid="save-decision">{t('ins.save')}</Button><Button onClick={() => setDecide(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Select label={t('ins.pre.decision')} value={d.decision} onChange={(e) => setD({ ...d, decision: e.target.value })} options={[{ value: 'approved', label: t('ins.pre.st.approved') }, { value: 'rejected', label: t('ins.pre.st.rejected') }]} />
                    <Input label={t('ins.pre.code')} hint={t('ins.pre.codeHint')} value={d.approval_code} onChange={(e) => setD({ ...d, approval_code: e.target.value })} error={errors.approval_code} />
                    {d.decision === 'approved' ? <Input type="number" min={0} label={t('ins.pre.approved')} value={d.approved_amount} onChange={(e) => setD({ ...d, approved_amount: e.target.value })} error={errors.approved_amount} /> : null}
                    <Input type="date" label={t('ins.pre.until')} hint={t('ins.pre.untilHint')} value={d.valid_until} onChange={(e) => setD({ ...d, valid_until: e.target.value })} error={errors.valid_until} />
                    <Textarea label={t('ins.notes')} value={d.note} onChange={(e) => setD({ ...d, note: e.target.value })} />
                </div>
            </Sheet>
        </AppLayout>
    );
}
