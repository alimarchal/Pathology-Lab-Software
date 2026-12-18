import { useState } from 'react';
import { Download, Send } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, EmptyState, Input, Select, Sheet, Textarea, type Tone } from '@/components/ui';
import { Day, Money, Pager, Rows, Section, type Col } from '@/components/insurance/kit';
import { useAct, type Paginated } from '@/lib/insurance';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Sub { id: string; submission_no: string; status: string; period_from: string | null; period_to: string | null; claim_count: number; total_amount: string; submitted_at: string | null; method: string | null; reference: string | null; insurer: string }
interface Ready { insurer_id: string; insurer: string; claims: number; amount: string }
const TONE: Record<string, Tone> = { draft: 'warning', submitted: 'success', cancelled: 'neutral' };

export default function SubmissionsIndex({ submissions, ready, filters }: { submissions: Paginated<Sub>; ready: Ready[]; filters: Record<string, string> }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const submit = can('claims.submit');
    const { act, busy, errors } = useAct();
    const [mk, setMk] = useState<Ready | null>(null);
    const [f, setF] = useState({ period_from: '', period_to: '', cover_note: '' });
    const [send, setSend] = useState<Sub | null>(null);
    const [s, setS] = useState({ method: 'email', reference: '' });

    const create = async () => { if (mk && (await act('post', '/insurance/submissions', { insurer_id: mk.insurer_id, period_from: f.period_from || null, period_to: f.period_to || null, cover_note: f.cover_note || null }))) setMk(null); };
    const markSent = async () => { if (send && (await act('post', `/insurance/submissions/${send.id}/send`, { method: s.method, reference: s.reference || null }))) setSend(null); };

    const rcols: Col<Ready>[] = [
        { key: 'i', header: t('ins.insurer'), primary: true, cell: (r) => r.insurer },
        { key: 'n', header: t('ins.sub.readyClaims'), end: true, cell: (r) => r.claims },
        { key: 'a', header: t('ins.claim.billed'), end: true, cell: (r) => <Money v={r.amount} /> },
        { key: 'x', header: '', end: true, cell: (r) => (submit ? <Button size="sm" variant="primary" onClick={() => { setF({ period_from: '', period_to: '', cover_note: '' }); setMk(r); }} data-testid={`batch-${r.insurer}`}>{t('ins.sub.create')}</Button> : null) },
    ];
    const cols: Col<Sub>[] = [
        { key: 'no', header: t('ins.sub.no'), primary: true, cell: (r) => <bdi dir="ltr" className="font-medium">{r.submission_no}</bdi> },
        { key: 'i', header: t('ins.insurer'), cell: (r) => r.insurer },
        { key: 'p', header: t('ins.sub.period'), cell: (r) => (r.period_from ? <span><Day v={r.period_from} /> - <Day v={r.period_to} /></span> : '-') },
        { key: 'c', header: t('ins.sub.claims'), end: true, cell: (r) => r.claim_count },
        { key: 'a', header: t('ins.claim.billed'), end: true, cell: (r) => <Money v={r.total_amount} /> },
        { key: 'st', header: t('ins.status'), cell: (r) => <Badge tone={TONE[r.status] ?? 'neutral'} dot>{t(`ins.sub.st.${r.status}` as MessageKey)}</Badge> },
        { key: 'x', header: '', end: true, cell: (r) => (
            <span className="inline-flex flex-wrap justify-end gap-1.5">
                <a className="inline-flex h-8 items-center gap-1 rounded-[10px] px-2.5 text-[13px] text-accent hover:bg-hover" href={`/insurance/submissions/${r.id}/pdf`} target="_blank" rel="noreferrer"><Download className="size-3.5" aria-hidden />{t('ins.sub.pdf')}</a>
                <a className="inline-flex h-8 items-center gap-1 rounded-[10px] px-2.5 text-[13px] text-accent hover:bg-hover" href={`/insurance/submissions/${r.id}/csv`}><Download className="size-3.5" aria-hidden />{t('ins.sub.csv')}</a>
                {submit && r.status !== 'submitted' && r.status !== 'cancelled' ? <Button size="sm" icon={<Send className="size-3.5" aria-hidden />} onClick={() => { setS({ method: 'email', reference: '' }); setSend(r); }} data-testid={`send-${r.submission_no}`}>{t('ins.sub.markSent')}</Button> : null}
                {submit && r.status !== 'submitted' && r.status !== 'cancelled' ? <Button size="sm" variant="ghost" onClick={() => void act('post', `/insurance/submissions/${r.id}/cancel`)}>{t('ins.act.cancel')}</Button> : null}
            </span>) },
    ];

    return (
        <AppLayout title={t('ins.sub.title')} wide>
            <p className="mb-4 max-w-3xl text-[15px] text-ink-2">{t('ins.sub.lead')}</p>
            <Section title={t('ins.sub.ready')}>
                {ready.length === 0 ? <p className="text-[14px] text-ink-3">{t('ins.sub.noReady')}</p> : <Rows cols={rcols} rows={ready} rowKey={(r) => r.insurer_id} label={t('ins.sub.ready')} />}
            </Section>
            <Section title={t('ins.sub.title')}>
                {submissions.data.length === 0 ? <EmptyState icon={Send} title={t('ins.sub.empty')} description={t('ins.sub.emptyHint')} /> : <Rows cols={cols} rows={submissions.data} rowKey={(r) => r.id} label={t('ins.sub.title')} />}
                <Pager page={submissions} url="/insurance/submissions" query={filters} />
            </Section>

            <Sheet open={mk !== null} onClose={() => setMk(null)} title={t('ins.sub.create')} description={mk?.insurer}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void create()} data-testid="save-batch">{t('ins.sub.create')}</Button><Button onClick={() => setMk(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <p className="text-[13px] text-ink-3">{t('ins.sub.createHint')}</p>
                    <Input type="date" label={t('ins.from')} value={f.period_from} onChange={(e) => setF({ ...f, period_from: e.target.value })} error={errors.period_from} />
                    <Input type="date" label={t('ins.to')} value={f.period_to} onChange={(e) => setF({ ...f, period_to: e.target.value })} error={errors.period_to} />
                    <Textarea label={t('ins.sub.note')} value={f.cover_note} onChange={(e) => setF({ ...f, cover_note: e.target.value })} />
                </div>
            </Sheet>
            <Sheet open={send !== null} onClose={() => setSend(null)} title={t('ins.sub.markSent')} description={send?.submission_no}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void markSent()} data-testid="confirm-send">{t('ins.save')}</Button><Button onClick={() => setSend(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Select label={t('ins.sub.method')} value={s.method} onChange={(e) => setS({ ...s, method: e.target.value })} options={['email', 'portal', 'courier', 'hand'].map((k) => ({ value: k, label: t(`ins.sub.m.${k}` as MessageKey) }))} />
                    <Input label={t('ins.sub.reference')} hint={t('ins.sub.referenceHint')} value={s.reference} onChange={(e) => setS({ ...s, reference: e.target.value })} error={errors.reference} />
                </div>
            </Sheet>
        </AppLayout>
    );
}
