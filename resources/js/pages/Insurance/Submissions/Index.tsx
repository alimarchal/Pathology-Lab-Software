import { useState } from 'react';
import { Download, FileText, Send, X } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Button, Input, Select, Sheet, Textarea, type Tone } from '@/components/ui';
import { Day, Money, Section } from '@/components/insurance/kit';
import { amount, useAct } from '@/lib/insurance';
import { useFlatList } from '@/lib/listController';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Sub { id: string; submission_no: string; status: string; period_from: string | null; period_to: string | null; claim_count: number; total_amount: string; submitted_at: string | null; method: string | null; reference: string | null; insurer: string }
interface Ready { insurer_id: string; insurer: string; claims: number; amount: string }
const KEYS = ['status'];
const ONLY = ['submissions', 'filters'];
const TONE: Record<string, Tone> = { draft: 'warning', submitted: 'success', cancelled: 'neutral' };

export default function SubmissionsIndex({ submissions, ready }: { submissions: Paginated<Sub>; ready: Ready[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const submit = can('claims.submit');
    const list = useFlatList(KEYS, ONLY);
    const { act, busy, errors } = useAct();
    const [mk, setMk] = useState<Ready | null>(null);
    const [f, setF] = useState({ period_from: '', period_to: '', cover_note: '' });
    const [send, setSend] = useState<Sub | null>(null);
    const [s, setS] = useState({ method: 'email', reference: '' });

    const create = async () => { if (mk && (await act('post', '/insurance/submissions', { insurer_id: mk.insurer_id, period_from: f.period_from || null, period_to: f.period_to || null, cover_note: f.cover_note || null }))) setMk(null); };
    const markSent = async () => { if (send && (await act('post', `/insurance/submissions/${send.id}/send`, { method: s.method, reference: s.reference || null }))) setSend(null); };

    const pending = (r: Sub) => submit && r.status === 'draft';
    const filters: FilterDef[] = [{ key: 'status', type: 'select', label: t('ins.status'), options: ['draft', 'submitted', 'cancelled'].map((k) => ({ value: k, label: t(`ins.sub.st.${k}` as MessageKey) })) }];
    const columns: DataListColumn<Sub>[] = [
        { key: 'no', header: t('ins.sub.no'), required: true, card: 'title', cell: (r) => <bdi dir="ltr" className="font-medium whitespace-nowrap">{r.submission_no}</bdi>, value: (r) => r.submission_no },
        { key: 'i', header: t('ins.insurer'), card: 'subtitle', cell: (r) => r.insurer },
        { key: 'p', header: t('ins.sub.period'), show: 'lg', cell: (r) => (r.period_from ? <span><Day v={r.period_from} /> - <Day v={r.period_to} /></span> : '-'), value: (r) => (r.period_from ? `${formatDate(r.period_from)} - ${formatDate(r.period_to)}` : '') },
        { key: 'c', header: t('ins.sub.claims'), align: 'end', cell: (r) => r.claim_count },
        { key: 'a', header: t('ins.claim.billed'), align: 'end', cell: (r) => <Money v={r.total_amount} />, value: (r) => amount(r.total_amount) },
        { key: 'ref', header: t('ins.sub.reference'), show: 'xl', cell: (r) => r.reference ?? '-' },
        { key: 'st', header: t('ins.status'), card: 'badge', cell: (r) => <Badge tone={TONE[r.status] ?? 'neutral'} dot>{t(`ins.sub.st.${r.status}` as MessageKey)}</Badge>, value: (r) => t(`ins.sub.st.${r.status}` as MessageKey) },
    ];
    const icon = 'size-4 text-ink-3';

    return (
        <AppLayout title={t('ins.sub.title')}>
            {ready.length > 0 ? (
                <Section title={t('ins.sub.ready')}>
                    <ul className="divide-y divide-line">
                        {ready.map((r) => (
                            <li key={r.insurer_id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-2.5 text-[13px] sm:px-6">
                                <span className="min-w-0 flex-1"><span className="font-medium text-ink">{r.insurer}</span> <span className="text-ink-3">· {t('ins.sub.nClaims', { n: r.claims })} · <Money v={r.amount} /></span></span>
                                {submit ? <Button size="sm" onClick={() => { setF({ period_from: '', period_to: '', cover_note: '' }); setMk(r); }} data-testid={`batch-${r.insurer}`}>{t('ins.sub.create')}</Button> : null}
                            </li>
                        ))}
                    </ul>
                </Section>
            ) : null}
            <DataList<Sub>
                id="insurance-submissions" title={t('ins.sub.title')} list={list} rows={submissions.data} meta={submissions} rowKey={(r) => r.id}
                rowActions={(r) => [
                    { key: 'send', label: t('ins.sub.markSent'), icon: <Send className={icon} aria-hidden />, hidden: !pending(r), onClick: () => { setS({ method: 'email', reference: '' }); setSend(r); } },
                    { key: 'pdf', label: t('ins.sub.pdf'), icon: <FileText className={icon} aria-hidden />, onClick: () => window.open(`/insurance/submissions/${r.id}/pdf`, '_blank', 'noopener') },
                    { key: 'csv', label: t('ins.sub.csv'), icon: <Download className={icon} aria-hidden />, onClick: () => { window.location.href = `/insurance/submissions/${r.id}/csv`; } },
                    { key: 'cancel', label: t('ins.sub.cancel'), danger: true, icon: <X className="size-4" aria-hidden />, hidden: !pending(r), onClick: () => void act('post', `/insurance/submissions/${r.id}/cancel`) },
                ]}
                quickKey="status" filters={filters} columns={columns}
                emptyTitle={t('ins.sub.empty')} emptyDescription={t('ins.sub.emptyHint')}
            />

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
