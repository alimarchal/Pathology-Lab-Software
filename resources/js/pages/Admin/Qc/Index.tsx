import { useCallback, useEffect, useMemo, useState } from 'react';
import { AlertOctagon, AlertTriangle, CheckCircle2, Gauge, Plus } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert } from '@/components/form';
import { Badge, Button, Select, Sheet, Skeleton, Tabs, Textarea, EmptyState, Input, useToast, type Tone } from '@/components/ui';
import { ChartFrame, DataTable, LeveyJennings, type LjPoint } from '@/components/admin/charts';
import { MasterList } from '@/components/admin/MasterList';
import { A, trimNumber, useLookup } from '@/lib/admin/api';
import { masterSpec } from '@/lib/admin/masters';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

interface Summary { id: string; name: string; lot_no: string; level: number | null; expiry_date: string | null; targets: number; runs_30d: number; last_run_id: string | null; last_run_at: string | null; last_status: string | null; needs_review: boolean }
interface Run { id: string; material_id: string; material: string; instrument: string | null; run_at: string; status: string; performed_by: string | null; reviewed_by: string | null; reviewed_at: string | null; results_count: number }
interface RunDetail extends Run { corrective_action: string | null; results: Array<{ parameter: string; code: string; value: string; mean: string; sd: string; z: string; rule: string | null; status: string }> }
interface Target { id: string; parameter_id: string; parameter: string; code: string; instrument_id: string | null; instrument: string | null; mean: string; sd: string }
interface Chart { material: string; mean: number; sd: number; stats: { n: number; mean: number; sd: number; cv_percent: number }; points: LjPoint[] }

const TONE: Record<string, Tone> = { pass: 'success', warning: 'warning', fail: 'danger' };
const ICON = { pass: CheckCircle2, warning: AlertTriangle, fail: AlertOctagon } as const;

export function QcStatus({ status }: { status: string | null }) {
    const { t } = useI18n();
    if (!status) return <span className="text-ink-3">{t('ad.qc.noRuns')}</span>;
    const Icon = ICON[status as keyof typeof ICON] ?? CheckCircle2;
    return <Badge tone={TONE[status] ?? 'neutral'}><Icon className="me-1 size-3.5" aria-hidden />{t(`ad.qc.st.${status}` as MessageKey)}</Badge>;
}

export default function QcIndex() {
    const { t } = useI18n();
    const { can } = usePermission();
    const [tab, setTab] = useState<'overview' | 'runs' | 'materials'>('overview');
    const [record, setRecord] = useState(false);
    const [tick, setTick] = useState(0);
    const bump = () => setTick((n) => n + 1);
    return (
        <AppLayout title={t('ad.qc.title')} wide actions={can('qc.run') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setRecord(true)} data-testid="qc-record">{t('ad.qc.record')}</Button> : undefined}>
            <div className="no-print mb-4"><Tabs items={[{ key: 'overview', label: t('ad.qc.overview') }, { key: 'runs', label: t('ad.qc.runs') }, { key: 'materials', label: t('ad.qc.materials') }]} value={tab} onChange={setTab} /></div>
            {tab === 'overview' ? <Overview key={tick} /> : tab === 'runs' ? <Runs key={tick} onChange={bump} /> : <MaterialsTab />}
            {record ? <RecordRun onClose={() => setRecord(false)} onSaved={() => { setRecord(false); bump(); }} /> : null}
        </AppLayout>
    );
}

function MaterialsTab() {
    const { t } = useI18n();
    const spec = useMemo(() => masterSpec('qc-materials', t), [t]);
    return spec ? <MasterList spec={spec} /> : null;
}

function Overview() {
    const { t } = useI18n();
    const [mats, setMats] = useState<Summary[] | null>(null);
    const [sel, setSel] = useState<string | null>(null);
    const [targets, setTargets] = useState<Target[]>([]);
    const [param, setParam] = useState('');
    const [days, setDays] = useState('30');
    const [chart, setChart] = useState<Chart | null>(null);
    const [busy, setBusy] = useState(false);
    const [err, setErr] = useState<string | null>(null);

    useEffect(() => {
        api.get<{ data: Summary[] }>(`${A}/qc/summary`).then((r) => { setMats(r.data); if (r.data[0]) setSel((s) => s ?? r.data[0]!.id); }).catch(() => setErr(t('common.error')));
    }, [t]);
    useEffect(() => {
        if (!sel) return;
        api.get<{ data: Target[] }>(`${A}/qc/materials/${sel}/targets`).then((r) => { setTargets(r.data); setParam(r.data[0]?.parameter_id ?? ''); }).catch(() => setErr(t('common.error')));
    }, [sel, t]);
    useEffect(() => {
        if (!sel || !param) { setChart(null); return; }
        setBusy(true);
        const tg = targets.find((x) => x.parameter_id === param);
        api.get<{ data: Chart }>(`${A}/qc/chart`, { material_id: sel, parameter_id: param, days, ...(tg?.instrument_id ? { instrument_id: tg.instrument_id } : {}) }).then((r) => setChart(r.data)).catch(() => setErr(t('common.error'))).finally(() => setBusy(false));
    }, [sel, param, days, targets, t]);

    if (err) return <FormAlert message={err} />;
    if (!mats) return <Skeleton className="h-48 w-full" />;
    if (mats.length === 0) return <EmptyState icon={Gauge} title={t('ad.qc.emptyTitle')} description={t('ad.qc.emptyHint')} />;
    const material = mats.find((m) => m.id === sel);
    const tg = targets.find((x) => x.parameter_id === param);
    return (
        <div className="flex flex-col gap-5">
            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3" aria-label={t('ad.qc.materials')}>
                {mats.map((m) => (
                    <li key={m.id}>
                        <button type="button" aria-pressed={m.id === sel} onClick={() => setSel(m.id)} className={`w-full rounded-2xl p-4 text-start shadow-sm transition ${m.id === sel ? 'bg-accent-soft ring-2 ring-[var(--accent)]' : 'bg-surface hover:bg-hover'}`}>
                            <span className="flex items-start justify-between gap-2"><span className="min-w-0"><span className="block truncate text-[15px] font-semibold text-ink">{m.name}</span><span className="block text-[13px] text-ink-2">{t('ad.f.lot')} {m.lot_no}{m.level !== null ? ` · ${t('ad.f.level')} ${m.level}` : ''}</span></span><QcStatus status={m.last_status} /></span>
                            <span className="mt-2 block text-[13px] text-ink-2">{t('ad.qc.runs30', { n: m.runs_30d })}{m.last_run_at ? ` · ${formatDate(m.last_run_at, true)}` : ''}</span>
                            {m.needs_review ? <span className="mt-1 block text-[13px] font-medium text-warning">{t('ad.qc.needsReview')}</span> : null}
                        </button>
                    </li>
                ))}
            </ul>
            {material ? (
                <ChartFrame
                    title={t('ad.qc.lj')}
                    subtitle={`${material.name} · ${tg?.parameter ?? ''}${tg?.instrument ? ` · ${tg.instrument}` : ''}`}
                    table={chart ? <DataTable head={[t('ad.f.date'), t('ad.qc.value'), 'z', t('ad.status'), t('ad.qc.rule')]} rows={chart.points.map((p) => [formatDate(p.at, true), trimNumber(p.value), p.z.toFixed(2), t(`ad.qc.st.${p.status}` as MessageKey), p.rule ? p.rule.replace('_', '-') : ''])} /> : null}
                >
                    <div className="no-print mb-3 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:max-w-xl">
                        <Select label={t('ad.f.parameter')} value={param} onChange={(e) => setParam(e.target.value)} options={targets.length ? targets.map((x) => ({ value: x.parameter_id, label: `${x.parameter}${x.instrument ? ` (${x.instrument})` : ''}` })) : [{ value: '', label: t('ad.qc.noTargets') }]} />
                        <Select label={t('ad.qc.window')} value={days} onChange={(e) => setDays(e.target.value)} options={['14', '30', '60', '90'].map((d) => ({ value: d, label: t('ad.qc.days', { n: d }) }))} />
                    </div>
                    {busy && !chart ? <Skeleton className="h-64 w-full" /> : chart && chart.points.length > 0 ? (
                        <>
                            <LeveyJennings points={chart.points} mean={chart.mean} sd={chart.sd} dateLabel={(iso) => formatDate(iso)} />
                            <dl className="mt-3 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
                                {([['n', String(chart.stats.n)], ['ad.qc.obsMean', trimNumber(chart.stats.mean)], ['SD', trimNumber(chart.stats.sd)], ['CV %', trimNumber(chart.stats.cv_percent)]] as const).map(([k, v]) => (
                                    <div key={k} className="rounded-xl bg-active px-3 py-2"><dt className="text-[12px] text-ink-3">{k.startsWith('ad.') ? t(k as MessageKey) : k}</dt><dd className="text-[16px] font-semibold tabular-nums text-ink">{v}</dd></div>
                                ))}
                            </dl>
                        </>
                    ) : <p className="py-8 text-center text-sm text-ink-3">{targets.length ? t('ad.qc.noPoints') : t('ad.qc.noTargets')}</p>}
                </ChartFrame>
            ) : null}
        </div>
    );
}

function Runs({ onChange }: { onChange: () => void }) {
    const { t } = useI18n();
    const materials = useLookup('qc-materials');
    const instruments = useLookup('instruments');
    const defaults = useMemo(() => ({ sort: '-run_at' }), []);
    const list = useFetchList<Run>(`${A}/qc/runs`, { defaults, syncUrl: false });
    const [open, setOpen] = useState<string | null>(null);
    const filters: FilterDef[] = [
        { key: 'material_id', type: 'select', label: t('ad.qc.material'), options: materials.rows.map((m) => ({ value: m.id, label: m.name })) },
        { key: 'instrument_id', type: 'select', label: t('ad.f.instrument'), options: instruments.rows.map((m) => ({ value: m.id, label: m.name })) },
        { key: 'status', type: 'select', label: t('ad.status'), options: ['pass', 'warning', 'fail'].map((s) => ({ value: s, label: t(`ad.qc.st.${s}` as MessageKey) })) },
        { key: 'unreviewed', type: 'select', label: t('ad.qc.review'), options: [{ value: '1', label: t('ad.qc.unreviewed') }] },
        { key: 'range', type: 'dateRange', label: t('ad.inv.period'), fromKey: 'from', toKey: 'to' },
    ];
    const columns: DataListColumn<Run>[] = [
        { key: 'at', header: t('ad.f.date'), sortKey: 'run_at', required: true, card: 'subtitle', cell: (r) => formatDate(r.run_at, true), value: (r) => r.run_at },
        { key: 'mat', header: t('ad.qc.material'), required: true, card: 'title', cell: (r) => r.material, value: (r) => r.material },
        { key: 'ins', header: t('ad.f.instrument'), show: 'lg', cell: (r) => r.instrument ?? '', value: (r) => r.instrument ?? '' },
        { key: 'n', header: t('ad.qc.results'), align: 'end', show: 'xl', cell: (r) => r.results_count, value: (r) => r.results_count },
        { key: 'by', header: t('ad.qc.by'), show: 'xl', cell: (r) => r.performed_by ?? '', value: (r) => r.performed_by ?? '' },
        { key: 'rev', header: t('ad.qc.review'), show: 'lg', cell: (r) => (r.reviewed_at ? r.reviewed_by ?? t('ad.qc.reviewed') : <span className="text-ink-3">{t('ad.qc.unreviewed')}</span>), value: (r) => r.reviewed_by ?? '' },
        { key: 'st', header: t('ad.status'), card: 'badge', cell: (r) => <QcStatus status={r.status} />, value: (r) => r.status },
    ];
    return (
        <>
            <DataList<Run> id="qc-runs" title={t('ad.qc.runs')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                onRowClick={(r) => setOpen(r.id)} emptyTitle={t('ad.qc.emptyRuns')} />
            {open ? <RunSheet id={open} onClose={() => setOpen(null)} onReviewed={() => { list.reload(); onChange(); }} /> : null}
        </>
    );
}

function RunSheet({ id, onClose, onReviewed }: { id: string; onClose: () => void; onReviewed: () => void }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const [run, setRun] = useState<RunDetail | null>(null);
    const [action, setAction] = useState('');
    const [err, setErr] = useState<string | null>(null);
    useEffect(() => { api.get<{ data: RunDetail }>(`${A}/qc/runs/${id}`).then((r) => { setRun(r.data); setAction(r.data.corrective_action ?? ''); }).catch(() => setErr(t('common.error'))); }, [id, t]);
    const review = async () => {
        try { await api.post(`${A}/qc/runs/${id}/review`, { corrective_action: action || null }); toast.success(t('ad.saved')); onReviewed(); onClose(); } catch (e) { setErr(e instanceof HttpError ? e.message : t('common.error')); }
    };
    return (
        <Sheet open onClose={onClose} title={run ? `${run.material} · ${formatDate(run.run_at, true)}` : t('ad.qc.run')} placement="right"
            footer={run && can('qc.approve') ? <Button variant="primary" onClick={() => void review()}>{run.reviewed_at ? t('ad.qc.updateReview') : t('ad.qc.markReviewed')}</Button> : undefined}>
            <FormAlert message={err} />
            {!run ? <Skeleton className="h-32 w-full" /> : (
                <div className="flex flex-col gap-4">
                    <div className="flex flex-wrap items-center gap-2"><QcStatus status={run.status} />{run.instrument ? <span className="text-sm text-ink-2">{run.instrument}</span> : null}</div>
                    <ul className="flex flex-col gap-2">
                        {run.results.map((r) => (
                            <li key={r.code + r.parameter} className="rounded-xl bg-active px-3 py-2 text-sm">
                                <div className="flex flex-wrap items-center justify-between gap-2"><span className="font-medium text-ink">{r.parameter}</span><QcStatus status={r.status} /></div>
                                <div className="mt-0.5 tabular-nums text-ink-2">{trimNumber(r.value)} · {t('ad.qc.mean')} {trimNumber(r.mean)} · SD {trimNumber(r.sd)} · z {Number(r.z).toFixed(2)}{r.rule ? ` · ${r.rule.replace('_', '-')}` : ''}</div>
                            </li>
                        ))}
                    </ul>
                    <Textarea label={t('ad.qc.corrective')} hint={t('ad.qc.correctiveHint')} value={action} onChange={(e) => setAction(e.target.value)} disabled={!can('qc.approve')} />
                </div>
            )}
        </Sheet>
    );
}

function RecordRun({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const materials = useLookup('qc-materials');
    const instruments = useLookup('instruments');
    const [material, setMaterial] = useState('');
    const [instrument, setInstrument] = useState('');
    const [targets, setTargets] = useState<Target[]>([]);
    const [values, setValues] = useState<Record<string, string>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const load = useCallback((m: string) => { setMaterial(m); setValues({}); if (m) api.get<{ data: Target[] }>(`${A}/qc/materials/${m}/targets`).then((r) => setTargets(r.data)); else setTargets([]); }, []);
    const shown = targets.filter((x) => !x.instrument_id || x.instrument_id === instrument);
    const save = async () => {
        setBusy(true); setErr(null);
        try {
            const results = shown.filter((x) => values[x.parameter_id] !== undefined && values[x.parameter_id] !== '').map((x) => ({ parameter_id: x.parameter_id, value: values[x.parameter_id] }));
            await api.post(`${A}/qc/runs`, { material_id: material, instrument_id: instrument || null, results });
            toast.success(t('ad.saved'));
            onSaved();
        } catch (e) { setErr(e instanceof HttpError ? (Object.values(e.firstErrors)[0] ?? e.message) : t('common.error')); } finally { setBusy(false); }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.qc.record')} placement="right" footer={<Button variant="primary" loading={busy} disabled={!material || Object.values(values).every((v) => v === '')} onClick={() => void save()}>{t('ad.save')}</Button>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={err} />
                <Select label={t('ad.qc.material')} value={material} onChange={(e) => load(e.target.value)} options={[{ value: '', label: t('ad.choose') }, ...materials.rows.map((m) => ({ value: m.id, label: m.name }))]} />
                <Select label={t('ad.f.instrument')} value={instrument} onChange={(e) => setInstrument(e.target.value)} options={[{ value: '', label: t('ad.none') }, ...instruments.rows.map((m) => ({ value: m.id, label: m.name }))]} />
                {material && shown.length === 0 ? <p className="text-sm text-ink-3">{t('ad.qc.noTargets')}</p> : null}
                {shown.map((x) => (
                    <Input key={x.id} label={`${x.parameter} (${t('ad.qc.mean')} ${trimNumber(x.mean)}, SD ${trimNumber(x.sd)})`} type="number" step="any" inputMode="decimal" value={values[x.parameter_id] ?? ''} onChange={(e) => setValues((v) => ({ ...v, [x.parameter_id]: e.target.value }))} />
                ))}
            </div>
        </Sheet>
    );
}
