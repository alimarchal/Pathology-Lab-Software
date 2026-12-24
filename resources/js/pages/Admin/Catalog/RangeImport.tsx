import { useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Download, FileCheck2, FileUp } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { FormAlert } from '@/components/form';
import { Badge, Button, SettingRow, SettingsGroup, buttonClass, useToast, type Tone } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { A, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

export interface Coverage { parameters: number; with_range: number; needed: number; open_bands: number; text_bands: number; percent: number }

interface Row {
    line: number;
    test_code: string;
    parameter_code: string;
    band: string;
    unit: string;
    low: string;
    high: string;
    status: 'created' | 'replaced' | 'unchanged' | 'error';
    errors: string[];
    warnings: string[];
}

interface Result {
    ok: boolean;
    dry_run: boolean;
    summary: { rows: number; created: number; replaced: number; unchanged: number; skipped_blank: number; errors: number; warnings: number };
    rows: Row[];
    truncated: boolean;
    coverage?: Coverage | null;
}

const TONE: Record<Row['status'], Tone> = { created: 'success', replaced: 'accent', unchanged: 'neutral', error: 'danger' };

export default function RangeImport({ coverage: initial }: { coverage: Coverage }) {
    const { t } = useI18n();
    const toast = useToast();
    const file = useRef<HTMLInputElement>(null);
    const [coverage, setCoverage] = useState(initial);
    const [picked, setPicked] = useState('');
    const [result, setResult] = useState<Result | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const run = async (dry: boolean) => {
        const f = file.current?.files?.[0];
        if (!f || busy) return;
        setBusy(true);
        setError(null);
        const fd = new FormData();
        fd.append('file', f);
        fd.append('dry_run', dry ? '1' : '0');
        try {
            const r = await api.post<Envelope<Result>>(`${A}/catalog/ranges/import`, fd);
            if (dry) setResult(r.data);
            else {
                setResult(r.data);
                if (r.data.coverage) setCoverage(r.data.coverage);
                toast.success(t('rng.result.done'));
                router.reload({ only: ['coverage'] });
            }
        } catch (e) {
            if (e instanceof HttpError && e.context && 'summary' in e.context) setResult(e.context as unknown as Result);
            else setResult(null);
            setError(e instanceof HttpError ? (e.firstErrors.file ?? e.message) : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const writable = result ? result.summary.created + result.summary.replaced : 0;
    const canApply = result !== null && result.dry_run && result.ok && writable > 0;

    return (
        <SettingsLayout wide title={t('rng.title')} subtitle={t('rng.intro')}>
            <CatalogNav />
            <SettingsGroup>
                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3.5 sm:px-5" data-testid="rng-coverage">
                    <h2 className="text-[14px] font-medium text-ink">{t('rng.coverage')}</h2>
                    <div className="h-2 min-w-32 flex-1 overflow-hidden rounded-full bg-active" role="img" aria-label={`${coverage.percent}%`}><div className="h-full rounded-full bg-accent" style={{ width: `${Math.min(100, coverage.percent)}%` }} /></div>
                    <p className="text-[13px] text-ink-2"><span className="ltr-iso font-semibold tabular-nums text-ink">{coverage.percent}%</span> · {t('rng.coverageOf', { with: coverage.with_range, total: coverage.parameters })}</p>
                </div>
                <SettingRow label={t('rng.step1')} help={t('rng.templateHint')}>
                    <div className="flex flex-wrap gap-2 sm:justify-end">
                        <a href={`${A}/catalog/ranges/template`} download className={buttonClass('secondary')} data-testid="rng-template"><Download className="size-4" aria-hidden />{t('rng.template')}</a>
                        <a href={`${A}/catalog/ranges/export`} download title={t('rng.exportHint')} className={buttonClass('ghost')} data-testid="rng-export">{t('rng.export')}</a>
                    </div>
                </SettingRow>
                <SettingRow label={t('rng.step2')} help={t('rng.fileHint')} stacked>
                    <div className="flex flex-wrap items-center gap-3">
                        <input ref={file} type="file" aria-label={t('rng.file')} accept=".csv,text/csv,text/plain" data-testid="rng-file" onChange={(e) => { setPicked(e.target.files?.[0]?.name ?? ''); setResult(null); setError(null); }} className="block min-w-0 flex-1 basis-56 rounded-[10px] bg-surface p-1.5 text-sm text-ink shadow-[0_0_0_1px_var(--border-strong)] file:me-3 file:rounded-lg file:border-0 file:bg-active file:px-3 file:py-1 file:text-sm" />
                        <Button variant={canApply ? 'secondary' : 'primary'} icon={<FileCheck2 className="size-4" aria-hidden />} disabled={!picked} loading={busy && !canApply} onClick={() => void run(true)} data-testid="rng-check">{t('rng.check')}</Button>
                    </div>
                </SettingRow>
            </SettingsGroup>

            {error ? <div className="mt-4"><FormAlert message={error} /></div> : null}

            {result ? (
                <section className="mt-4 rounded-2xl bg-surface p-5 shadow-sm" aria-labelledby="rng-res" data-testid="rng-result">
                    <h2 id="rng-res" className="text-[15px] font-semibold text-ink">{result.dry_run ? (result.ok ? t('rng.result.ok') : t('rng.result.bad')) : result.ok ? t('rng.result.done') : t('rng.result.bad')}</h2>
                    <dl className="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-[13px]">
                        {([['rows', result.summary.rows], ['created', result.summary.created], ['replaced', result.summary.replaced], ['unchanged', result.summary.unchanged], ['blank', result.summary.skipped_blank], ['errors', result.summary.errors], ['warnings', result.summary.warnings]] as const).filter(([k, n]) => n > 0 || k === 'rows' || k === 'errors').map(([k, n]) => (
                            <div key={k} className="flex items-baseline gap-1.5"><dt className="text-ink-3">{t(`rng.sum.${k}` as 'rng.sum.rows')}</dt><dd className={`font-semibold tabular-nums ${k === 'errors' && n > 0 ? 'text-danger' : 'text-ink'}`}>{n}</dd></div>
                        ))}
                    </dl>

                    {result.rows.length ? (
                        <div className="mt-4">
                            
                            <table className="w-full table-fixed border-collapse text-start text-[13px]">
                                <thead>
                                    <tr className="text-ink-3">
                                        <th scope="col" className="w-14 px-2 py-1.5 text-start font-medium">{t('rng.col.line')}</th>
                                        <th scope="col" className="w-[28%] px-2 py-1.5 text-start font-medium">{t('rng.col.test')}</th>
                                        <th scope="col" className="px-2 py-1.5 text-start font-medium max-md:hidden">{t('rng.col.band')}</th>
                                        <th scope="col" className="w-[18%] px-2 py-1.5 text-start font-medium">{t('rng.col.range')}</th>
                                        <th scope="col" className="w-[34%] px-2 py-1.5 text-start font-medium">{t('rng.col.result')}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {result.rows.map((r) => (
                                        <tr key={r.line} className="border-t border-line align-top" data-testid={`rng-row-${r.line}`} data-status={r.status}>
                                            <td className="px-2 py-1.5 tabular-nums text-ink-3">{r.line}</td>
                                            <td className="px-2 py-1.5 [overflow-wrap:anywhere]"><span className="ltr-iso font-medium">{r.test_code}</span> / <span className="ltr-iso">{r.parameter_code}</span></td>
                                            <td className="px-2 py-1.5 text-ink-2 [overflow-wrap:anywhere] max-md:hidden">{r.band}</td>
                                            <td className="px-2 py-1.5 tabular-nums [overflow-wrap:anywhere]"><span className="ltr-iso">{[r.low, r.high].filter(Boolean).join(' - ')}</span> <span className="ltr-iso text-ink-3">{r.unit}</span></td>
                                            <td className="px-2 py-1.5">
                                                <Badge tone={TONE[r.status]}>{t(`rng.st.${r.status}` as 'rng.st.error')}</Badge>
                                                {r.errors.length ? <ul className="mt-1 list-disc ps-4 text-danger">{r.errors.map((e) => <li key={e} className="[overflow-wrap:anywhere]">{e}</li>)}</ul> : null}
                                                {r.warnings.length ? <ul className="mt-1 list-disc ps-4 text-ink-3">{r.warnings.map((e) => <li key={e} className="[overflow-wrap:anywhere]">{e}</li>)}</ul> : null}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            {result.truncated ? <p className="mt-2 text-[12px] text-ink-3">{t('rng.truncated')}</p> : null}
                        </div>
                    ) : null}

                    {canApply ? (
                        <div className="mt-5 flex flex-wrap items-center gap-3 border-t border-line pt-4">
                            <Button variant="primary" icon={<FileUp className="size-4" aria-hidden />} loading={busy} onClick={() => void run(false)} data-testid="rng-apply">{t('rng.apply', { n: writable })}</Button>
                            <p className="min-w-0 flex-1 text-[13px] text-ink-3">{t('rng.applyHint')}</p>
                        </div>
                    ) : null}
                </section>
            ) : null}
        </SettingsLayout>
    );
}
