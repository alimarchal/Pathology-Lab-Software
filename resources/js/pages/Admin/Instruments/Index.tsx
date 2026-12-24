import { useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Sheet, Tabs, useToast } from '@/components/ui';
import { SpecField, type FieldSpec } from '@/components/admin/kit';
import { A, useLookup, type Envelope } from '@/lib/admin/api';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { formatDate } from '@/lib/format';
import { Defaults } from '@/pages/Admin/Instruments/Analyzer';
import type { Tone } from '@/components/ui';

interface Inst { id: string; code: string; name: string; branch: string | null; department: string | null; status: string; interface_type: string; is_active: boolean; calibration_due_on: string | null; has_key: boolean; last_message_at: string | null; maps_count: number | null }
interface Msg { id: string; instrument: string | null; protocol: string; status: string; sample_barcode: string | null; results_created: number; results_queued: number; error: string | null; received_at: string }

const IFACES = ['none', 'astm', 'hl7', 'file'];
const STATUS_TONE: Record<string, Tone> = { active: 'success', maintenance: 'warning', retired: 'neutral' };
const daysTo = (d: string | null) => (d ? Math.round((new Date(d).getTime() - Date.now()) / 86400000) : null);

export default function InstrumentsIndex() {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<'list' | 'defaults' | 'log'>('list');
    const [creating, setCreating] = useState(false);
    const tabs = [{ key: 'list' as const, label: t('ad.ins.title') }, { key: 'defaults' as const, label: t('an.mode.deptTitle') }, ...(can('analyzer.view') ? [{ key: 'log' as const, label: t('ad.ins.log') }] : [])];
    return (
        <SettingsLayout wide
            title={t('ad.settings.i.instruments')}
            actions={tab === 'list' && can('instruments.manage') ? (
                <>
                    <Button onClick={() => setCreating(true)} data-testid="ins-new">{t('mc.ins.manual')}</Button>
                    <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => router.visit('/instruments/add-machine')} data-testid="ins-add-machine">{t('mc.add')}</Button>
                </>
            ) : undefined}
        >
            {tabs.length > 1 ? <div className="no-print mb-4"><Tabs items={tabs} value={tab} onChange={setTab} /></div> : null}
            {tab === 'list' ? <InstrumentList /> : tab === 'defaults' ? <Defaults manage={can('instruments.manage')} /> : <MessageLog />}
            {creating ? <NewInstrument onClose={() => setCreating(false)} /> : null}
        </SettingsLayout>
    );
}

function InstrumentList() {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<Inst>(`${A}/instruments`, { defaults, syncUrl: false });
    const departments = useLookup('departments');
    const filters: FilterDef[] = [
        { key: 'status', type: 'select', label: t('ad.status'), options: ['active', 'maintenance', 'retired'].map((s) => ({ value: s, label: t(`ad.ins.st.${s}` as MessageKey) })) },
        { key: 'interface_type', type: 'select', label: t('ad.ins.iface'), options: IFACES.map((s) => ({ value: s, label: t(`ad.ins.if.${s}` as MessageKey) })) },
        { key: 'department_id', type: 'select', label: t('ad.f.department'), options: departments.rows.map((d) => ({ value: d.id, label: d.name })) },
    ];
    const columns: DataListColumn<Inst>[] = [
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => <span className="font-medium">{r.name}</span>, value: (r) => r.name },
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso">{r.code}</span>, value: (r) => r.code },
        { key: 'branch', header: t('ad.f.branch'), show: 'lg', cell: (r) => r.branch ?? '', value: (r) => r.branch ?? '' },
        { key: 'dept', header: t('ad.f.department'), show: 'lg', cell: (r) => r.department ?? '', value: (r) => r.department ?? '' },
        { key: 'if', header: t('ad.ins.iface'), show: 'lg', cell: (r) => t(`ad.ins.if.${r.interface_type}` as MessageKey), value: (r) => r.interface_type },
        { key: 'maps', header: t('ad.ins.maps'), align: 'end', show: 'xl', cell: (r) => r.maps_count ?? 0, value: (r) => r.maps_count ?? 0 },
        { key: 'seen', header: t('ad.ins.lastSeen'), show: 'xl', cell: (r) => (r.last_message_at ? formatDate(r.last_message_at, true) : r.has_key ? t('ad.ins.never') : t('ad.ins.noKey')), value: (r) => r.last_message_at ?? '' },
        { key: 'cal', header: t('ad.ins.calDue'), show: 'lg', cell: (r) => { const d = daysTo(r.calibration_due_on); return r.calibration_due_on ? <span className={d !== null && d < 0 ? 'font-medium text-danger' : d !== null && d < 30 ? 'text-warning' : undefined}>{formatDate(r.calibration_due_on)}</span> : ''; }, value: (r) => r.calibration_due_on ?? '' },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => <Badge tone={STATUS_TONE[r.status] ?? 'neutral'}>{t(`ad.ins.st.${r.status}` as MessageKey)}</Badge>, value: (r) => r.status },
    ];
    return (
        <DataList<Inst> id="instruments" title={t('ad.settings.i.instruments')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} quickKey="status" columns={columns} searchKey="name"
                rowHref={(r) => `/instruments/${r.id}`} emptyTitle={t('ad.ins.empty')} emptyDescription={t('ad.ins.emptyHint')} />
    );
}

function NewInstrument({ onClose }: { onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const form = useApiForm<Record<string, unknown>>({ code: '', name: '', branch_id: null, department_id: null, interface_type: 'astm', manufacturer: '', model: '' });
    const specs: FieldSpec[] = [
        { key: 'code', label: t('ad.f.code'), type: 'text', required: true, upper: true }, { key: 'name', label: t('ad.f.name'), type: 'text', required: true },
        { key: 'branch_id', label: t('ad.f.branch'), type: 'lookup', lookup: 'branches', required: true }, { key: 'department_id', label: t('ad.f.department'), type: 'lookup', lookup: 'departments' },
        { key: 'interface_type', label: t('ad.ins.iface'), type: 'select', options: IFACES.map((s) => ({ value: s, label: t(`ad.ins.if.${s}` as MessageKey) })), hint: t('ad.ins.ifaceHint') },
        { key: 'manufacturer', label: t('ad.f.manufacturer'), type: 'text' }, { key: 'model', label: t('ad.ins.model'), type: 'text' },
    ];
    const save = async () => {
        try {
            const r = await form.submit<Envelope<{ id: string }>>('POST', `${A}/instruments`, { manufacturer: form.data.manufacturer || null, model: form.data.model || null });
            toast.success(t('ad.saved'));
            router.visit(`/instruments/${r.data.id}`);
        } catch { /* in form */ }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.new', { what: t('ad.n.instrument') })} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={form.processing} onClick={() => void save()} data-testid="ins-save">{t('ad.createContinue')}</Button></>}>
            <form className="flex flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                {specs.map((s) => <SpecField key={s.key} spec={s} value={form.data[s.key]} onChange={(v) => form.set(s.key, v)} error={form.errors[s.key]} />)}
                <button type="submit" className="sr-only" tabIndex={-1}>{t('common.save')}</button>
            </form>
        </Sheet>
    );
}

function MessageLog() {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: '-received_at' }), []);
    const list = useFetchList<Msg>(`${A}/instruments/messages`, { defaults, syncUrl: false });
    const instruments = useLookup('instruments');
    const filters: FilterDef[] = [
        { key: 'instrument_id', type: 'select', label: t('ad.ins.one'), options: instruments.rows.map((i) => ({ value: i.id, label: i.name })) },
        { key: 'status', type: 'text', label: t('ad.status') },
        { key: 'range', type: 'dateRange', label: t('ad.ins.received'), fromKey: 'from', toKey: 'to' },
    ];
    const columns: DataListColumn<Msg>[] = [
        { key: 'at', header: t('ad.ins.received'), sortKey: 'received_at', required: true, card: 'subtitle', cell: (r) => formatDate(r.received_at, true), value: (r) => formatDate(r.received_at, true) },
        { key: 'ins', header: t('ad.ins.one'), required: true, card: 'title', cell: (r) => r.instrument ?? '', value: (r) => r.instrument ?? '' },
        { key: 'bc', header: t('ad.ins.barcode'), cell: (r) => <span className="ltr-iso">{r.sample_barcode ?? ''}</span>, value: (r) => r.sample_barcode ?? '' },
        { key: 'proto', header: t('ad.ins.protocol'), show: 'lg', cell: (r) => r.protocol, value: (r) => r.protocol },
        { key: 'res', header: t('ad.ins.results'), align: 'end', show: 'lg', cell: (r) => `${r.results_created} / ${r.results_queued}`, value: (r) => `${r.results_created}/${r.results_queued}` },
        { key: 'st', header: t('ad.status'), sortKey: 'status', card: 'badge', cell: (r) => <Badge tone={r.error ? 'danger' : r.status === 'processed' ? 'success' : 'neutral'}>{r.status}</Badge>, value: (r) => r.status },
        { key: 'err', header: t('ad.ins.error'), show: 'xl', cell: (r) => r.error ?? '', value: (r) => r.error ?? '' },
    ];
    return <DataList<Msg> id="analyzer-log" title={t('ad.ins.log')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns} searchKey="sample_barcode" emptyTitle={t('ad.ins.noMessages')} />;
}
