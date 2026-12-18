import { useCallback, useEffect, useState } from 'react';
import { ExternalLink, Printer, Wand2 } from 'lucide-react';
import { Badge, Button, Checkbox, Skeleton, useToast } from '@/components/ui';
import { Section } from '@/components/admin/kit';
import { FlowDiagram, type FlowCheck, type FlowStep } from '@/components/analyzer/FlowDiagram';
import { usePrint } from '@/components/print/usePrint';
import { A, type Envelope } from '@/lib/admin/api';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface LinkRow { label: string; url: string; status: 'checked' | 'unchecked' }
interface Software { name: string; why: string; url: string | null; status: string }
export interface SetupCardData { title: string; flow: FlowStep[]; software: Software[]; links: LinkRow[]; warnings: string[]; verify: string; server_host: string | null }
interface Sim { supported: boolean; reason?: string; raw?: string; mapped?: number; unmapped?: string[]; lines?: Array<{ code: string; value: string; unit: string | null; mapped: boolean; parameter: string | null; test: string | null; stored_value: string | null }> }
interface Suggestion { analyzer_code: string; label: string | null; candidates: Array<{ parameter_id: string; parameter: string; code: string; test: string; score: number; reason: string }> }

/** Flow diagram + test connection + sample-message simulator + "map missing codes" + what to install + links + one-page connection card. */
export function MachineConnect({ instrumentId, instrumentName, instrumentCode, manage, onMapped }: { instrumentId: string; instrumentName: string; instrumentCode: string; manage: boolean; onMapped?: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const { print } = usePrint();
    const [card, setCard] = useState<SetupCardData | null | undefined>(undefined);
    const [checks, setChecks] = useState<FlowCheck[] | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [sim, setSim] = useState<Sim | null>(null);
    const [withUnknown, setWithUnknown] = useState(false);
    const [sugg, setSugg] = useState<Suggestion[] | null>(null);
    const [pick, setPick] = useState<Record<string, string>>({});

    const loadSuggestions = useCallback(async () => {
        const r = await api.get<Envelope<Suggestion[]>>(`${A}/instruments/${instrumentId}/map-suggestions`);
        setSugg(r.data);
        setPick(Object.fromEntries(r.data.filter((s) => s.candidates[0] && s.candidates[0].score >= 80).map((s) => [s.analyzer_code, s.candidates[0]!.parameter_id])));
    }, [instrumentId]);
    useEffect(() => {
        api.get<Envelope<SetupCardData | null>>(`${A}/instruments/${instrumentId}/setup-card`).then((r) => setCard(r.data)).catch(() => setCard(null));
        void loadSuggestions().catch(() => setSugg([]));
    }, [instrumentId, loadSuggestions]);

    if (card === undefined) return <Skeleton className="h-64 w-full" />;
    if (card === null) return null;

    const test = async () => {
        setBusy('test');
        try { const r = await api.post<Envelope<{ checks: FlowCheck[] }>>(`${A}/instruments/${instrumentId}/test-connection`); setChecks(r.data.checks); } catch (e) { toast.error(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(null); }
    };
    const simulate = async () => {
        setBusy('sim');
        try { const r = await api.post<Envelope<Sim>>(`${A}/instruments/${instrumentId}/simulate`, { with_unknown_code: withUnknown }); setSim(r.data); } catch (e) { toast.error(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(null); }
    };
    const accept = async () => {
        const choices = Object.entries(pick).filter(([, id]) => id).map(([analyzer_code, parameter_id]) => ({ analyzer_code, parameter_id }));
        if (choices.length === 0) return;
        setBusy('map');
        try { const r = await api.post<Envelope<{ created: number }>>(`${A}/instruments/${instrumentId}/map-suggestions`, { choices }); toast.success(t('mc.mapped', { n: r.data.created })); await loadSuggestions(); onMapped?.(); } catch (e) { toast.error(e instanceof Error ? e.message : t('common.error')); } finally { setBusy(null); }
    };

    return (
        <div className="flex flex-col gap-5" data-testid="machine-connect">
            <div className="print-scope" data-testid="connection-card">
                <Section title={t('mc.flow')} hint={t('mc.flowHint')} action={
                    <div className="no-print flex flex-wrap items-center gap-2">
                        {manage ? <Button variant="primary" loading={busy === 'test'} onClick={() => void test()} data-testid="test-connection">{busy === 'test' ? t('mc.testing') : t('mc.test')}</Button> : null}
                        <Button icon={<Printer className="size-4" aria-hidden />} onClick={() => print({ orientation: 'portrait', scoped: true, title: `${instrumentCode} connection card` })} data-testid="print-card">{t('mc.print')}</Button>
                    </div>}>
                    <p className="print-only mb-3 text-[13px]"><strong>{t('mc.cardFor')}</strong>: {instrumentName} ({instrumentCode}) | {card.title}{card.server_host ? ` | ${t('mc.cardServer')}: ${card.server_host}` : ''}</p>
                    <FlowDiagram steps={card.flow} checks={checks} />
                    <p className="no-print mt-3 text-[12px] text-ink-3">{t('mc.testNote')}</p>
                    {checks ? (
                        <ul className="mt-3 flex flex-col gap-1 text-[13px]" data-testid="check-list">
                            {checks.map((c) => <li key={c.key}><span className="font-medium">{t(`mc.st.${c.status}` as 'mc.st.ok')}</span>: {c.title}{c.fix ? <span className="text-ink-2"> {c.fix}</span> : null}</li>)}
                        </ul>
                    ) : null}
                    <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div>
                            <h3 className="text-[13px] font-semibold text-ink">{t('mc.software')}</h3>
                            {card.software.length === 0 ? <p className="text-[13px] text-ink-2" data-testid="software-none">{t('mc.softwareNone')}</p> : (
                                <ul className="mt-1 flex flex-col gap-1 text-[13px]" data-testid="software-list">
                                    {card.software.map((s) => <li key={s.name}>{s.name}{s.url ? <> <a className="ltr-iso text-accent underline" href={s.url} target="_blank" rel="noreferrer noopener">{s.url.replace('https://', '')}</a></> : null}</li>)}
                                </ul>
                            )}
                        </div>
                        <div>
                            <h3 className="text-[13px] font-semibold text-ink">{t('mc.links')}</h3>
                            <ul className="mt-1 flex flex-col gap-1 text-[13px]" data-testid="links-list">
                                {card.links.map((l) => (
                                    <li key={l.url + l.label} className="flex flex-wrap items-center gap-x-2">
                                        <a className="inline-flex items-center gap-1 text-accent underline" href={l.url} target="_blank" rel="noreferrer noopener"><ExternalLink className="size-3.5" aria-hidden />{l.label}</a>
                                        <span className="ltr-iso text-[12px] text-ink-3">{l.url.replace('https://', '')}</span>
                                        <Badge tone={l.status === 'checked' ? 'success' : 'neutral'}>{l.status === 'checked' ? t('mc.linkChecked') : t('mc.linkUnchecked')}</Badge>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                    {card.warnings.length > 0 ? (
                        <div className="mt-4 rounded-xl bg-surface-2 p-3 text-[13px]"><h3 className="font-semibold text-ink">{t('mc.warnings')}</h3><ul className="mt-1 list-disc ps-5 text-ink-2">{card.warnings.map((w) => <li key={w}>{w}</li>)}</ul></div>
                    ) : null}
                    <p className="mt-3 text-[12px] font-medium text-warning">{card.verify}</p>
                </Section>
            </div>

            {manage ? (
                <Section title={t('mc.simulate')} hint={t('mc.simulateHint')}>
                    <div className="flex flex-wrap items-center gap-4">
                        <Button loading={busy === 'sim'} onClick={() => void simulate()} data-testid="simulate">{t('mc.simulate')}</Button>
                        <Checkbox label={t('mc.simUnknown')} checked={withUnknown} onChange={(e) => setWithUnknown(e.target.checked)} />
                    </div>
                    {sim ? (
                        sim.supported && sim.lines ? (
                            <div className="mt-4 flex flex-col gap-3" data-testid="sim-result">
                                <p className="text-[13px] font-medium" role="status">{t('mc.simMapped', { mapped: sim.mapped ?? 0, total: sim.lines.length })}</p>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[420px] text-start text-[13px]">
                                        <thead><tr className="text-ink-3"><th className="py-1 pe-3 text-start font-medium">{t('mc.simCode')}</th><th className="py-1 pe-3 text-start font-medium">{t('mc.simValue')}</th><th className="py-1 text-start font-medium">{t('mc.simParam')}</th></tr></thead>
                                        <tbody>
                                            {sim.lines.map((l) => (
                                                <tr key={l.code} className="border-t border-line">
                                                    <td className="ltr-iso py-1 pe-3 font-mono">{l.code}</td><td className="ltr-iso py-1 pe-3">{l.stored_value ?? l.value} {l.unit ?? ''}</td>
                                                    <td className="py-1">{l.mapped ? `${l.parameter} (${l.test})` : <Badge tone="warning">{t('mc.simUnmapped')}</Badge>}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                <details><summary className="cursor-pointer text-[13px] text-accent">{t('mc.raw')}</summary><pre className="ltr-iso mt-2 max-h-56 overflow-auto rounded-lg bg-surface-2 p-3 text-[12px] whitespace-pre-wrap break-all">{sim.raw?.replace(/\r/g, '\n')}</pre></details>
                            </div>
                        ) : <p className="mt-3 text-[13px] text-ink-2">{sim.reason}</p>
                    ) : null}
                </Section>
            ) : null}

            <Section title={t('mc.suggest')} hint={t('mc.suggestHint')} action={manage && sugg && sugg.length > 0 ? <Button variant="primary" icon={<Wand2 className="size-4" aria-hidden />} loading={busy === 'map'} onClick={() => void accept()} data-testid="accept-suggestions">{t('mc.suggestAccept')}</Button> : null}>
                {sugg === null ? <Skeleton className="h-16 w-full" /> : sugg.length === 0 ? <p className="text-[13px] text-ink-2">{t('mc.suggestNone')}</p> : (
                    <ul className="grid grid-cols-1 gap-3 lg:grid-cols-2" data-testid="suggestions">
                        {sugg.map((s) => (
                            <li key={s.analyzer_code} className="rounded-xl bg-surface-2 p-3 text-[13px]">
                                <p className="font-semibold text-ink"><span className="ltr-iso font-mono">{s.analyzer_code}</span> <span className="font-normal text-ink-2">{s.label}</span></p>
                                {s.candidates.length === 0 ? <p className="mt-1 text-ink-3">{t('mc.suggestNoMatch')}</p> : (
                                    <div role="radiogroup" aria-label={s.analyzer_code} className="mt-1 flex flex-col gap-1">
                                        {s.candidates.map((c) => (
                                            <label key={c.parameter_id} className="flex cursor-pointer items-center gap-2">
                                                <input type="radio" className="size-[18px] accent-[var(--accent)]" name={`sg-${s.analyzer_code}`} checked={pick[s.analyzer_code] === c.parameter_id} onChange={() => setPick({ ...pick, [s.analyzer_code]: c.parameter_id })} disabled={!manage} />
                                                <span className="min-w-0">{c.parameter} <span className="ltr-iso text-ink-3">({c.code}, {c.test})</span> <span className="text-ink-3">{t('mc.suggestScore', { n: c.score })}</span></span>
                                            </label>
                                        ))}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </Section>
        </div>
    );
}
