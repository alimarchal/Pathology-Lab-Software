import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowRight, Ban, FileText, Plus, Printer, Undo2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { useConfirm } from '@/components/form';
import { Badge, Button, Card, Checkbox, Input, Select, Sheet, Textarea, useToast, type Tone } from '@/components/ui';
import { useLabError } from '@/components/lab/badges';
import { ScanInput } from '@/components/lab/ScanInput';
import { SamplesTabs } from '@/components/lab/SamplesTabs';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { api } from '@/lib/http';
import { formatDate } from '@/lib/format';
import type { Paginated } from '@/types/shared';

interface TransferRow {
    id: string;
    manifest_no: string;
    status: 'requested' | 'in_transit' | 'received' | 'rejected' | 'cancelled';
    from_branch_id: string;
    to_branch_id: string;
    from_branch: string;
    to_branch: string;
    barcode: string;
    sample_type: string;
    order_no: string;
    patient: string;
    patient_mrn: string;
    courier: string | null;
    temperature_note: string | null;
    rejection_note: string | null;
    requested_at: string;
    dispatched_at: string | null;
    received_at: string | null;
}
interface Branch { id: string; code: string; name: string }
interface Props {
    transfers: Paginated<TransferRow>;
    branches: Branch[];
    current_branch_id: string | null;
    can: { send: boolean; receive: boolean };
}
interface Manifest {
    manifest_no: string;
    status: string;
    from: { name: string; code: string };
    to: { name: string; code: string };
    courier: string | null;
    temperature_note: string | null;
    items: Array<{ transfer_id: string; barcode: string; sample_type: string; initials: string; mrn: string; order_no: string; tests: string; status: TransferRow['status'] }>;
}
interface Lookup { barcode: string; sample_type: string | null; patient: string | null; mrn: string | null; order_no: string | null; send_block: string | null }
interface Scanned extends Lookup { error?: string }

const ONLY = ['transfers'];
const DEFAULTS = { sort: '-requested_at' };
const TONE: Record<TransferRow['status'], Tone> = { requested: 'neutral', in_transit: 'accent', received: 'success', rejected: 'danger', cancelled: 'neutral' };

export function TransferStatus({ status }: { status: TransferRow['status'] }) {
    const { t } = useI18n();
    return <Badge tone={TONE[status]} dot>{t(`xfer.status.${status}` as MessageKey)}</Badge>;
}

/** Samples > Transfers: send tubes to another branch of the company, print the manifest, receive arriving tubes by scan. */
export default function SampleTransfers({ transfers, branches, current_branch_id, can }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const [formOpen, setFormOpen] = useState(false);
    const [manifest, setManifest] = useState<Manifest | null>(null);
    const [refuse, setRefuse] = useState<TransferRow | null>(null);
    const [refuseNote, setRefuseNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [recvNote, setRecvNote] = useState('');
    const [recvLog, setRecvLog] = useState<Array<{ ok: boolean; text: string }>>([]);
    const [noteOpen, setNoteOpen] = useState(false);
    const confirm = useConfirm();
    const reload = () => router.reload({ only: ONLY });

    const openManifest = async (no: string) => {
        try {
            const res = await api.get<{ data: Manifest }>(`/lab/transfers/manifests/${no}`);
            setManifest(res.data);
        } catch (e) {
            toast.error(err(e));
        }
    };

    const receive = async (codes: string[], note?: string) => {
        setBusy(true);
        try {
            const res = await api.post<{ data: { received: string[]; failed: Array<{ barcode: string; reason: string }> } }>('/lab/transfers/receive', { barcodes: codes, condition_note: note || null });
            const lines = [
                ...res.data.received.map((c) => ({ ok: true, text: t('xfer.receive.ok', { code: c }) })),
                ...res.data.failed.map((f) => ({ ok: false, text: `${f.barcode}: ${t(`lab.err.${f.reason}` as MessageKey)}` })),
            ];
            setRecvLog((l) => [...lines, ...l].slice(0, 8));
            if (codes.length > 1) toast.info(t('xfer.receive.summary', { ok: res.data.received.length, bad: res.data.failed.length }));
            reload();
            return res.data;
        } catch (e) {
            toast.error(err(e));
            return null;
        } finally {
            setBusy(false);
        }
    };

    const post = async (url: string, doneKey: MessageKey, body?: unknown) => {
        setBusy(true);
        try {
            await api.post(url, body);
            toast.success(t(doneKey));
            reload();
            return true;
        } catch (e) {
            toast.error(err(e));
            return false;
        } finally {
            setBusy(false);
        }
    };

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'barcode', type: 'text', label: t('lab.f.barcode') },
        { key: 'direction', type: 'select', label: t('xfer.f.direction'), options: [{ value: 'out', label: t('xfer.dir.out') }, { value: 'in', label: t('xfer.dir.in') }] },
        { key: 'manifest_no', type: 'text', label: t('xfer.f.manifest') },
        { key: 'order_no', type: 'text', label: t('lab.f.orderNo') },
        { key: 'mrn', type: 'text', label: t('lab.f.mrn') },
        { key: 'status', type: 'select', label: t('lab.f.status'), options: [{ value: '', label: t('lab.f.any') }, ...(['requested', 'in_transit', 'received', 'rejected', 'cancelled'] as const).map((s) => ({ value: s, label: t(`xfer.status.${s}` as MessageKey) }))] },
        { key: 'from_branch_id', type: 'select', label: t('xfer.f.from'), options: [{ value: '', label: t('lab.f.any') }, ...branches.map((b) => ({ value: b.id, label: b.name }))] },
        { key: 'to_branch_id', type: 'select', label: t('xfer.f.to'), options: [{ value: '', label: t('lab.f.any') }, ...branches.map((b) => ({ value: b.id, label: b.name }))] },
        { key: 'date', type: 'dateRange', label: t('lab.f.created'), fromKey: 'from', toKey: 'to' },
    ], [t, branches]);

    /** on its way to the branch the person works in, and they may receive */
    const arriving = (r: TransferRow) => can.receive && r.status === 'in_transit' && r.to_branch_id === current_branch_id;
    const columns = useMemo<DataListColumn<TransferRow>[]>(() => [
        { key: 'barcode', header: t('lab.f.barcode'), sortKey: 'barcode', required: true, card: 'title', cell: (r) => <span className="ltr-iso font-mono font-medium">{r.barcode}</span>, value: (r) => r.barcode },
        { key: 'manifest', header: t('xfer.f.manifest'), sortKey: 'manifest_no', card: 'subtitle', cell: (r) => <span className="ltr-iso whitespace-nowrap">{r.manifest_no}</span>, value: (r) => r.manifest_no },
        { key: 'patient', header: t('lab.f.patient'), cell: (r) => <span className="whitespace-nowrap"><span className="ltr-iso font-medium">{r.patient}</span> <span className="ltr-iso text-ink-3">{r.patient_mrn}</span></span>, value: (r) => `${r.patient} ${r.patient_mrn}`, printWidth: 2 },
        { key: 'type', header: t('lab.f.sampleType'), show: 'lg', cell: (r) => r.sample_type, value: (r) => r.sample_type },
        { key: 'route', header: `${t('xfer.f.from')} / ${t('xfer.f.to')}`, cell: (r) => <span className="inline-flex flex-wrap items-center gap-x-1.5">{r.from_branch}<ArrowRight className="size-3.5 text-ink-3 rtl:rotate-180" aria-hidden />{r.to_branch}</span>, value: (r) => `${r.from_branch} > ${r.to_branch}`, printWidth: 3 },
        { key: 'status', header: t('lab.f.status'), sortKey: 'status', card: 'badge', cell: (r) => <TransferStatus status={r.status} />, value: (r) => t(`xfer.status.${r.status}` as MessageKey) },
        { key: 'sent', header: t('xfer.f.sent'), sortKey: 'dispatched_at', show: 'xl', cell: (r) => <span className="whitespace-nowrap">{formatDate(r.dispatched_at ?? r.requested_at, true)}</span>, value: (r) => formatDate(r.dispatched_at ?? r.requested_at, true) },
        {
            key: 'actions', header: t('lab.f.nextStep'), align: 'end', required: true, card: 'meta', value: () => '',
            cell: (r) => (arriving(r) ? <span className="no-print" onClick={(e) => e.stopPropagation()}><Button size="sm" onClick={() => void receive([r.barcode])}>{t('lab.sample.receive')}</Button></span> : null),
        },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    ], [t, can, current_branch_id]);

    const manifestIncoming = manifest?.items.filter((i) => i.status === 'in_transit') ?? [];

    return (
        <AppLayout
            title={t('nav.i.transfers')}
            actions={can.send ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setFormOpen(true)} data-testid="new-transfer">{t('xfer.new')}</Button> : null}
        >
            <SamplesTabs active="transfers" />
            {can.receive ? (
                <Card className="mb-4 px-4 py-3">
                    <ScanInput label={t('xfer.receive.scan')} action={t('lab.sample.receive')} onScan={(c) => void receive([c], recvNote)} busy={busy} autoFocus={false} />
                    {noteOpen
                        ? <div className="mt-3 max-w-md"><Input label={t('xfer.receive.note')} value={recvNote} onChange={(e) => setRecvNote(e.target.value)} maxLength={255} autoFocus /></div>
                        : <button type="button" onClick={() => setNoteOpen(true)} className="mt-2 rounded text-[13px] font-medium text-accent hover:underline">{t('xfer.receive.addNote')}</button>}
                    {recvLog.length > 0 ? (
                        <ul className="mt-3 flex flex-col gap-1" aria-live="polite" data-testid="receive-log">
                            {recvLog.map((l, i) => <li key={i} className={`text-sm font-medium ${l.ok ? 'text-success' : 'text-danger'}`}>{l.text}</li>)}
                        </ul>
                    ) : null}
                </Card>
            ) : null}
            <DataList<TransferRow>
                id="sample-transfers" title={t('xfer.title')} list={list} rows={transfers.data} meta={transfers} rowKey={(r) => r.id} searchKey="barcode" filters={filters} columns={columns}
                onRowClick={(r) => void openManifest(r.manifest_no)}
                quickKey="direction" searchPlaceholder={t('xfer.searchPh')}
                rowActions={(r) => [
                    { key: 'manifest', label: t('xfer.manifest.open'), icon: <FileText className="size-4 text-ink-3" aria-hidden />, onClick: () => void openManifest(r.manifest_no) },
                    { key: 'refuse', label: t('xfer.reject'), icon: <Ban className="size-4" aria-hidden />, danger: true, onClick: () => { setRefuseNote(''); setRefuse(r); }, hidden: !arriving(r) },
                    { key: 'cancel', label: t('xfer.cancel'), icon: <Undo2 className="size-4" aria-hidden />, danger: true, onClick: () => void post(`/lab/transfers/${r.id}/cancel`, 'xfer.cancel.done'), hidden: !(can.send && ['requested', 'in_transit'].includes(r.status) && r.from_branch_id === current_branch_id) },
                ]}
                emptyTitle={t('xfer.empty')} emptyDescription={t('xfer.empty.hint')}
            />

            <NewTransfer open={formOpen} onClose={() => setFormOpen(false)} branches={branches.filter((b) => b.id !== current_branch_id)} onCreated={(no) => { setFormOpen(false); reload(); void openManifest(no); }} />

            <Sheet
                open={manifest !== null} onClose={() => setManifest(null)} placement="right" title={t('xfer.manifest.title', { no: manifest?.manifest_no ?? '' })}
                description={manifest ? `${manifest.from.name} → ${manifest.to.name}` : undefined}
                footer={manifest ? (
                    <>
                        <Button onClick={() => window.open(`/lab/transfers/manifests/${manifest.manifest_no}/pdf`, '_blank', 'noopener')} data-testid="manifest-print"><Printer className="size-4" aria-hidden />{t('xfer.manifest.print')}</Button>
                        {can.send && manifest.items.some((i) => i.status === 'requested') ? <Button variant="primary" loading={busy} onClick={async () => { if (await post(`/lab/transfers/manifests/${manifest.manifest_no}/dispatch`, 'xfer.manifest.sent')) setManifest(null); }}>{t('xfer.manifest.send')}</Button> : null}
                        {can.send && manifest.items.some((i) => ['requested', 'in_transit'].includes(i.status)) ? <Button variant="ghost" loading={busy} onClick={async () => { if ((await confirm({ title: t('xfer.manifest.confirmCancel'), danger: true, confirmLabel: t('xfer.manifest.cancel') })).confirmed && await post(`/lab/transfers/manifests/${manifest.manifest_no}/cancel`, 'xfer.manifest.cancelled')) setManifest(null); }}>{t('xfer.manifest.cancel')}</Button> : null}
                        {can.receive && manifestIncoming.length > 0 && manifest.to.code && branches.some((b) => b.id === current_branch_id && b.code === manifest.to.code) ? <Button variant="primary" loading={busy} onClick={async () => { await receive(manifestIncoming.map((i) => i.barcode)); setManifest(null); }}>{t('xfer.manifest.receiveAll')}</Button> : null}
                    </>
                ) : null}
            >
                {manifest ? (
                    <div className="flex flex-col gap-3">
                        <p className="text-sm text-ink-2">{[manifest.courier, manifest.temperature_note].filter(Boolean).join(' · ')}</p>
                        <p className="text-sm font-medium">{t('xfer.manifest.tubes', { n: manifest.items.length })}</p>
                        <ul className="divide-y divide-line rounded-xl ring-1 ring-line">
                            {manifest.items.map((i) => (
                                <li key={i.transfer_id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                                    <span><span className="ltr-iso font-mono font-medium">{i.barcode}</span> <span className="text-ink-2">{i.sample_type}</span></span>
                                    <span className="flex items-center gap-2"><span className="ltr-iso">{i.initials} {i.mrn}</span><TransferStatus status={i.status} /></span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : null}
            </Sheet>

            <Sheet
                open={refuse !== null} onClose={() => setRefuse(null)} placement="center" title={t('xfer.reject.title')} description={t('xfer.reject.desc')}
                footer={<><Button onClick={() => setRefuse(null)}>{t('common.cancel')}</Button><Button variant="danger" loading={busy} disabled={refuseNote.trim().length < 3} onClick={async () => { if (refuse && await post(`/lab/transfers/${refuse.id}/reject`, 'xfer.reject.done', { note: refuseNote })) setRefuse(null); }}>{t('xfer.reject')}</Button></>}
            >
                <Textarea label={t('xfer.reject.note')} value={refuseNote} onChange={(e) => setRefuseNote(e.target.value)} rows={3} maxLength={255} data-autofocus />
            </Sheet>
        </AppLayout>
    );
}

/** Scan tubes, pick the destination, create (and by default send) one manifest. */
function NewTransfer({ open, onClose, branches, onCreated }: { open: boolean; onClose: () => void; branches: Branch[]; onCreated: (manifestNo: string) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [to, setTo] = useState('');
    const [tubes, setTubes] = useState<Scanned[]>([]);
    const [reason, setReason] = useState('');
    const [courier, setCourier] = useState('');
    const [temp, setTemp] = useState('');
    const [sendNow, setSendNow] = useState(true);
    const [busy, setBusy] = useState(false);
    const bad = tubes.some((x) => x.error);

    const scan = async (code: string) => {
        if (tubes.some((x) => x.barcode === code)) {
            toast.info(t('xfer.form.duplicate', { code }));
            return;
        }
        try {
            const res = await api.post<{ data: Lookup }>('/lab/transfers/lookup', { barcode: code });
            const d = res.data;
            setTubes((l) => [...l, { ...d, error: d.send_block ? t(`xfer.block.${d.send_block}` as MessageKey) : undefined }]);
        } catch {
            setTubes((l) => [...l, { barcode: code, sample_type: null, patient: null, mrn: null, order_no: null, send_block: 'not_found', error: t('xfer.block.not_found') }]);
        }
    };

    const submit = async () => {
        setBusy(true);
        try {
            const res = await api.post<{ data: { manifest_no: string } }>('/lab/transfers', { barcodes: tubes.map((x) => x.barcode), to_branch_id: to, reason: reason || null, courier: courier || null, temperature_note: temp || null, send_now: sendNow });
            toast.success(t('xfer.form.created', { no: res.data.manifest_no }));
            setTubes([]);
            setReason('');
            setCourier('');
            setTemp('');
            onCreated(res.data.manifest_no);
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Sheet
            open={open} onClose={onClose} placement="right" title={t('xfer.form.title')} description={t('xfer.form.desc')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} disabled={!to || tubes.length === 0 || bad} onClick={() => void submit()} data-testid="transfer-submit">{t('xfer.form.submit')}</Button></>}
        >
            <div className="flex flex-col gap-4">
                <Select label={t('xfer.form.to')} required value={to} onChange={(e) => setTo(e.target.value)} options={[{ value: '', label: t('xfer.form.toPick') }, ...branches.map((b) => ({ value: b.id, label: `${b.name} (${b.code})` }))]} />
                <ScanInput label={t('xfer.form.scan')} onScan={scan} autoFocus={false} />
                {tubes.length === 0 ? <p className="text-sm text-ink-3">{t('xfer.form.noTubes')}</p> : (
                    <ul className="divide-y divide-line rounded-xl ring-1 ring-line" data-testid="scanned-tubes">
                        {tubes.map((x) => (
                            <li key={x.barcode} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                <span>
                                    <span className="ltr-iso font-mono font-medium">{x.barcode}</span> <span className="text-ink-2">{x.sample_type}</span>
                                    {x.error ? <span role="alert" className="ms-2 font-medium text-danger">{x.error}</span> : <span className="ltr-iso ms-2 text-ink-3">{x.patient} {x.mrn}</span>}
                                </span>
                                <Button size="sm" variant="ghost" aria-label={t('xfer.form.remove', { code: x.barcode })} onClick={() => setTubes((l) => l.filter((y) => y.barcode !== x.barcode))}>×</Button>
                            </li>
                        ))}
                    </ul>
                )}
                {bad ? <p className="text-xs text-danger">{t('xfer.form.fix')}</p> : null}
                <Input label={t('xfer.form.courier')} value={courier} onChange={(e) => setCourier(e.target.value)} maxLength={120} />
                <Input label={t('xfer.form.temp')} hint={t('xfer.form.tempHint')} value={temp} onChange={(e) => setTemp(e.target.value)} maxLength={120} />
                <Input label={t('xfer.form.reason')} hint={t('xfer.form.reasonHint')} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={255} />
                <Checkbox label={t('xfer.form.sendNow')} checked={sendNow} onChange={(e) => setSendNow(e.target.checked)} />
            </div>
        </Sheet>
    );
}
