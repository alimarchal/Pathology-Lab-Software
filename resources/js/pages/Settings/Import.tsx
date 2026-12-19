import { useMemo, useState } from 'react';
import { Check, Download, FileUp, Upload } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { SettingsShell } from '@/components/settings';
import { Badge, Button, Card, CardHeader, Checkbox, Input, Select, Table, useToast, type Column } from '@/components/ui';
import { FormAlert } from '@/components/form';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';

interface FieldDef { field: string; label: string; required: boolean; hint: string }
interface KindDef { key: string; label: string; template: string; fields: FieldDef[] }
interface Recent { id: string; kind: string; file: string; status: string; totals: Record<string, unknown> | null; at: string }
interface Props { kinds: KindDef[]; limits: { rows: number; csv_kb: number; zip_kb: number }; recent: Recent[] }
interface Upload { token: string; headers: string[]; rows: number; mapping: Record<string, string>; sample: string[][]; needs_zip: boolean }
interface PreviewRow { line: number; status: 'new' | 'duplicate' | 'already_imported' | 'error'; summary: string; errors: string[]; warnings: string[] }
interface Report {
    total: number; new: number; duplicates: number; already_imported: number; invalid: number; created: number; committed: boolean; run_id: string | null;
    rows: PreviewRow[]; errors: Array<{ line: number; messages: string[] }>; blocking: string[]; extra: Record<string, unknown>;
}

const STEPS = ['im.step1', 'im.step2', 'im.step3', 'im.step4', 'im.step5'] as const;
const tone = (s: PreviewRow['status']) => (s === 'new' ? 'success' : s === 'error' ? 'danger' : 'neutral');

/** Settings > Import: pick what to bring over, upload, match columns, check the first rows, confirm. */
export default function ImportPage({ kinds, limits, recent }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [step, setStep] = useState(0);
    const [kind, setKind] = useState<KindDef>(kinds[0]!);
    const [file, setFile] = useState<File | null>(null);
    const [zip, setZip] = useState<File | null>(null);
    const [up, setUp] = useState<Upload | null>(null);
    const [mapping, setMapping] = useState<Record<string, string>>({});
    const [goLive, setGoLive] = useState('');
    const [skip, setSkip] = useState(false);
    const [report, setReport] = useState<Report | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const k = (key: string) => `im.kind.${key}` as MessageKey;
    const isOpening = kind.key === 'opening_balances';
    const isLegacy = kind.key === 'legacy_reports';
    const base = `/settings/import/${kind.key}`;
    const fail = (e: unknown) => setError(e instanceof HttpError ? e.message : t('common.error'));

    const reset = () => { setStep(0); setFile(null); setZip(null); setUp(null); setMapping({}); setReport(null); setSkip(false); setError(null); };

    const upload = async () => {
        if (!file) return;
        setBusy(true); setError(null);
        try {
            const fd = new FormData();
            fd.append('file', file);
            if (zip) fd.append('zip', zip);
            const r = await api.post<Upload>(`${base}/upload`, fd);
            setUp(r); setMapping(r.mapping); setStep(2);
        } catch (e) { fail(e); } finally { setBusy(false); }
    };

    const payload = () => ({ token: up!.token, mapping, go_live_date: goLive || null, skip_invalid: skip, file_name: file?.name ?? 'upload.csv' });

    const preview = async () => {
        setBusy(true); setError(null);
        try {
            setReport(await api.post<Report>(`${base}/preview`, payload()));
            setStep(3);
        } catch (e) { if (e instanceof HttpError && e.status === 410) setError(t('im.expired')); else fail(e); } finally { setBusy(false); }
    };

    const commit = async () => {
        setBusy(true); setError(null);
        try {
            const r = await api.post<Report>(`${base}/commit`, payload());
            setReport(r);
            if (r.committed) { toast.success(t('im.doneTitle')); setStep(4); }
        } catch (e) { fail(e); } finally { setBusy(false); }
    };

    const headerOptions = useMemo(() => [{ value: '', label: t('im.notInFile') }, ...(up?.headers ?? []).map((h) => ({ value: h, label: h }))], [up, t]);
    const missing = kind.fields.some((f) => f.required && !mapping[f.field]);
    const canCommit = report !== null && report.blocking.length === 0 && report.new > 0 && (report.invalid === 0 || skip);

    const cols: Column<PreviewRow>[] = [
        { key: 'line', header: t('im.colLine'), cell: (r) => <span className="ltr-iso">{r.line}</span> },
        { key: 'row', header: t('im.colRow'), cell: (r) => <span className="ltr-iso">{r.summary}</span> },
        {
            key: 'st', header: t('im.colStatus'),
            cell: (r) => (
                <span className="flex flex-col items-start gap-1">
                    <Badge tone={tone(r.status)} dot>{t(`im.st${r.status[0]!.toUpperCase()}${r.status.slice(1)}` as MessageKey)}</Badge>
                    {[...r.errors, ...r.warnings].map((m, i) => <span key={i} className={cn('text-xs', r.errors.length ? 'text-danger' : 'text-ink-3')}>{m}</span>)}
                </span>
            ),
        },
    ];

    return (
        <AppLayout title={t('im.title')}>
            <SettingsShell title={t('im.title')} description={t('im.intro')}>

            <ol className="mb-6 flex flex-wrap gap-2" aria-label={t('im.title')} data-testid="im-steps">
                {STEPS.map((s, i) => (
                    <li key={s} aria-current={i === step ? 'step' : undefined} className={cn('inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-[13px]', i === step ? 'bg-accent-soft font-semibold text-accent' : i < step ? 'bg-success-soft text-success' : 'bg-active text-ink-3')}>
                        {i < step ? <Check className="size-3.5" aria-hidden /> : <span className="ltr-iso">{i + 1}</span>}
                        {t(s)}
                    </li>
                ))}
            </ol>

            {error ? <div className="mb-4"><FormAlert message={error} /></div> : null}

            {step === 0 ? (
                <Card className="p-2" data-testid="im-kinds">
                    <ul>
                        {kinds.map((x) => (
                            <li key={x.key}>
                                <button type="button" onClick={() => { setKind(x); setStep(1); setError(null); }} className="flex min-h-16 w-full items-center justify-between gap-4 rounded-xl px-4 py-3 text-start transition hover:bg-hover" data-testid={`im-kind-${x.key}`}>
                                    <span>
                                        <span className="block text-[15px] font-medium text-ink">{t(k(x.key))}</span>
                                        <span className="block text-[13px] text-ink-3">{t(`im.desc.${x.key}` as MessageKey)}</span>
                                    </span>
                                    <FileUp className="size-5 shrink-0 text-ink-3" aria-hidden />
                                </button>
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}

            {step === 1 ? (
                <Card className="max-w-2xl">
                    <CardHeader title={t(k(kind.key))} description={t(`im.desc.${kind.key}` as MessageKey)} />
                    <div className="space-y-5 px-6 pb-6">
                        <a href={kind.template} className="inline-flex items-center gap-2 text-[14px] font-medium text-accent" data-testid="im-template"><Download className="size-4" aria-hidden />{t('im.template')}</a>
                        <p className="text-[13px] text-ink-3">{t('im.templateHint')}</p>
                        <Input type="file" label={t('im.chooseFile')} accept=".csv,text/csv,text/plain" onChange={(e) => setFile(e.target.files?.[0] ?? null)} data-testid="im-file" />
                        {isLegacy ? <Input type="file" label={t('im.chooseZip')} hint={t('im.zipHint')} accept=".zip,application/zip" onChange={(e) => setZip(e.target.files?.[0] ?? null)} data-testid="im-zip" /> : null}
                        {isLegacy ? <p className="rounded-xl bg-active px-4 py-3 text-[13px] text-ink-2">{t('im.legacyNote')}</p> : null}
                        <p className="text-[13px] text-ink-3">{t('im.limits', { rows: limits.rows, kb: limits.csv_kb })}</p>
                        <div className="flex gap-2">
                            <Button onClick={reset}>{t('im.back')}</Button>
                            <Button variant="primary" icon={<Upload className="size-4" aria-hidden />} loading={busy} disabled={!file || (isLegacy && !zip)} onClick={() => void upload()} data-testid="im-upload">{t('im.upload')}</Button>
                        </div>
                    </div>
                </Card>
            ) : null}

            {step === 2 && up ? (
                <Card className="max-w-3xl">
                    <CardHeader title={t('im.step3')} description={`${t('im.rowsFound', { n: up.rows })} · ${t('im.matchIntro')}`} />
                    <div className="space-y-4 px-6 pb-6" data-testid="im-mapping">
                        {kind.fields.map((f) => (
                            <div key={f.field} className="grid grid-cols-1 items-end gap-2 sm:grid-cols-2">
                                <div>
                                    <p className="text-[14px] font-medium text-ink">{f.label} {f.required ? <Badge tone="warning">{t('im.required')}</Badge> : null}</p>
                                    {f.hint ? <p className="text-[12px] text-ink-3">{f.hint}</p> : null}
                                </div>
                                <Select label={t('im.column')} value={mapping[f.field] ?? ''} options={headerOptions} onChange={(e) => setMapping((m) => ({ ...m, [f.field]: e.target.value }))} data-testid={`im-map-${f.field}`} />
                            </div>
                        ))}
                        {isOpening ? <Input type="date" label={t('im.goLive')} hint={t('im.goLiveHint')} value={goLive} max={new Date().toISOString().slice(0, 10)} onChange={(e) => setGoLive(e.target.value)} required data-testid="im-golive" /> : null}
                        <div className="flex gap-2 pt-2">
                            <Button onClick={() => setStep(1)}>{t('im.back')}</Button>
                            <Button variant="primary" loading={busy} disabled={missing || (isOpening && !goLive)} onClick={() => void preview()} data-testid="im-preview">{t('im.preview')}</Button>
                        </div>
                    </div>
                </Card>
            ) : null}

            {step === 3 && report ? (
                <div className="space-y-5" data-testid="im-report">
                    <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                        {([['im.sumTotal', report.total], ['im.sumNew', report.new], ['im.sumDup', report.duplicates], ['im.sumSeen', report.already_imported], ['im.sumBad', report.invalid]] as const).map(([label, n]) => (
                            <Card key={label} className="p-4"><p className="text-[12px] text-ink-3">{t(label)}</p><p className="mt-1 text-[22px] font-semibold text-ink"><span className="ltr-iso">{n}</span></p></Card>
                        ))}
                    </div>
                    {report.blocking.length ? <FormAlert message={`${t('im.blocked')}: ${report.blocking.join(' ')}`} /> : null}
                    {Object.keys(report.extra).length ? (
                        <p className="text-[13px] text-ink-2">{Object.entries(report.extra).filter(([, v]) => typeof v !== 'object').map(([key, v]) => `${key.replace(/_/g, ' ')}: ${String(v)}`).join(' · ')}</p>
                    ) : null}
                    <Card>
                        <Table columns={cols} rows={report.rows} rowKey={(r) => String(r.line)} caption={t('im.step4')} />
                    </Card>
                    {report.errors.length ? (
                        <Card className="p-5">
                            <h3 className="mb-2 text-[15px] font-semibold text-ink">{t('im.errorsHeading')}</h3>
                            <ul className="space-y-1 text-[13px] text-danger">{report.errors.slice(0, 50).map((e) => <li key={e.line}><span className="ltr-iso">#{e.line}</span> {e.messages.join(' ')}</li>)}</ul>
                        </Card>
                    ) : null}
                    {report.invalid > 0 && report.blocking.length === 0 ? <Checkbox label={t('im.skipInvalid')} checked={skip} onChange={(e) => setSkip(e.target.checked)} data-testid="im-skip" /> : null}
                    <div className="flex gap-2">
                        <Button onClick={() => setStep(2)}>{t('im.back')}</Button>
                        <Button variant="primary" loading={busy} disabled={!canCommit} onClick={() => void commit()} data-testid="im-commit">{t('im.confirm')}</Button>
                    </div>
                </div>
            ) : null}

            {step === 4 && report ? (
                <Card className="max-w-2xl p-6" data-testid="im-done">
                    <h2 className="flex items-center gap-2 text-[17px] font-semibold text-ink"><Check className="size-5 text-success" aria-hidden />{t('im.doneTitle')}</h2>
                    <p className="mt-2 text-[15px] text-ink-2">{t('im.doneCreated', { n: report.created })}</p>
                    {typeof report.extra.households_linked === 'number' && report.extra.households_linked > 0 ? <p className="mt-1 text-[14px] text-ink-3">{t('im.households', { n: report.extra.households_linked })}</p> : null}
                    <div className="mt-5"><Button variant="primary" onClick={reset}>{t('im.doneNext')}</Button></div>
                </Card>
            ) : null}

            {step === 0 && recent.length ? (
                <Card className="mt-6">
                    <CardHeader title={t('im.recent')} />
                    <ul className="divide-y divide-line px-2 pb-2">
                        {recent.map((r) => (
                            <li key={r.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-[14px]">
                                <span><span className="font-medium text-ink">{t(k(r.kind))}</span> <span className="ltr-iso text-ink-3">{r.file}</span></span>
                                <span className="flex items-center gap-3"><Badge tone={r.status === 'committed' ? 'success' : 'danger'} dot>{r.status}</Badge><span className="ltr-iso text-ink-3">{formatDate(r.at, true)}</span></span>
                            </li>
                        ))}
                    </ul>
                </Card>
            ) : null}
        </SettingsShell>
        </AppLayout>
    );
}
