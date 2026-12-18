import { useEffect, useState } from 'react';
import { AlertTriangle, Check, ShieldCheck, X } from 'lucide-react';
import { Badge, Button, Select, Switch } from '@/components/ui';
import { CoverageSheet } from '@/components/insurance/CoverageSheet';
import { api } from '@/lib/http';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';

export interface InsSel { on: boolean; coverage: string; preauth: string }
export const NO_INSURANCE: InsSel = { on: false, coverage: '', preauth: '' };

export interface InsQuote {
    coverage: { id: string; insurer: string; plan: string; member_no: string };
    lines: Array<{ name: string; standard: string; contract: string; covered: boolean; exclusion: string | null; preauth: string; copay: string; insurer: string; patient: string }>;
    totals: { billed: string; covered: string; copay: string; insurer: string; patient: string; over_limit: string };
    limits: { remaining: string | null };
    warnings: Array<{ code: string; message: string }>;
}

interface Cov { id: string; insurer: string; plan: string; member_no: string; usable: boolean; unusable_reason: string | null; remaining_limit: string | null; valid_to: string }
interface Pre { id: string; preauth_no: string; approval_code: string | null; status: string }

/** "Bill to insurance" on the order screen. Shown only when the lab uses the insurance module and the user may view coverage. */
export function OrderInsurancePanel({ patientId, value, onChange, quote }: { patientId: string; value: InsSel; onChange: (v: InsSel) => void; quote: InsQuote | null | undefined }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [covs, setCovs] = useState<Cov[] | null>(null);
    const [pres, setPres] = useState<Pre[]>([]);
    const [adding, setAdding] = useState(false);
    const [version, setVersion] = useState(0);

    useEffect(() => {
        setCovs(null);
        api.get<{ data: Cov[] }>(`/insurance/patients/${patientId}/coverages`).then((r) => setCovs(r.data)).catch(() => setCovs([]));
    }, [patientId, version]);
    useEffect(() => {
        setPres([]);
        if (!value.on || !value.coverage) return;
        api.get<{ preauths: { data: Pre[] } }>('/insurance/preauths', { patient_coverage_id: value.coverage, status: 'approved' }).then((r) => setPres(r.preauths.data)).catch(() => setPres([]));
    }, [value.on, value.coverage]);

    if (!can('insurance.view')) return null;
    const usable = (covs ?? []).filter((c) => c.usable);
    const toggle = (on: boolean) => onChange({ on, coverage: on ? (value.coverage || usable[0]?.id || '') : '', preauth: '' });

    return (
        <div className="mt-4 rounded-xl p-4 shadow-[0_0_0_1px_var(--border)]" data-testid="insurance-panel">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="flex items-center gap-2 text-[15px] font-semibold text-ink"><ShieldCheck className="size-4 text-accent" aria-hidden />{t('ins.order.title')}</h2>
                    <p className="mt-0.5 text-[13px] text-ink-3">{covs === null ? t('ins.loading') : covs.length === 0 ? t('ins.order.none') : t('ins.order.hint')}</p>
                </div>
                {covs && covs.length > 0 ? <Switch checked={value.on} onChange={toggle} label={t('ins.order.title')} data-testid="insurance-toggle" /> : null}
            </div>
            {covs && covs.length === 0 && can('insurance.verify') ? <Button className="mt-3" size="sm" onClick={() => setAdding(true)} data-testid="add-coverage">{t('ins.cov.add')}</Button> : null}

            {value.on ? (
                <div className="mt-4 flex flex-col gap-3">
                    <Select label={t('ins.cov.title')} value={value.coverage} onChange={(e) => onChange({ ...value, coverage: e.target.value, preauth: '' })} data-testid="insurance-coverage"
                        options={(covs ?? []).map((c) => ({ value: c.id, label: `${c.insurer} · ${c.plan} · ${c.member_no}${c.usable ? '' : ` (${t('ins.cov.notUsable')})`}` }))} />
                    {(() => { const c = (covs ?? []).find((x) => x.id === value.coverage); return c && !c.usable ? <p role="alert" className="flex items-start gap-1.5 text-[13px] text-danger"><X className="mt-0.5 size-4 shrink-0" aria-hidden />{c.unusable_reason}</p> : null; })()}
                    {pres.length > 0 ? <Select label={t('ins.order.preauth')} hint={t('ins.order.preauthHint')} value={value.preauth} onChange={(e) => onChange({ ...value, preauth: e.target.value })} options={[{ value: '', label: t('ins.order.preauthAuto') }, ...pres.map((p) => ({ value: p.id, label: `${p.preauth_no}${p.approval_code ? ` (${p.approval_code})` : ''}` }))]} /> : null}
                    {can('insurance.verify') ? <Button size="sm" variant="ghost" className="self-start" onClick={() => setAdding(true)}>{t('ins.cov.addAnother')}</Button> : null}

                    {quote ? (
                        <div data-testid="insurance-summary">
                            <ul className="divide-y divide-line rounded-xl bg-hover px-3 text-[13px]">
                                {quote.lines.map((l, i) => (
                                    <li key={i} className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2">
                                        <span className="min-w-0 break-words">{l.name}{!l.covered ? <Badge tone="danger">{t('ins.order.notCovered')}</Badge> : l.preauth === 'missing' ? <Badge tone="warning">{t('ins.order.needsPreauth')}</Badge> : <Check className="ms-1 inline size-3.5 text-success" aria-label={t('ins.order.covered')} />}</span>
                                        <span className="tabular-nums text-ink-2"><bdi dir="ltr">{l.contract}</bdi> → <bdi dir="ltr" className="font-medium text-ink">{l.patient}</bdi></span>
                                    </li>
                                ))}
                            </ul>
                            <dl className="mt-3 flex flex-col gap-1 text-[14px]">
                                <div className="flex justify-between"><dt className="text-ink-3">{t('ins.order.insurerPays')}</dt><dd className="tabular-nums" data-testid="insurer-share"><bdi dir="ltr">{quote.totals.insurer}</bdi></dd></div>
                                <div className="flex justify-between"><dt className="text-ink-3">{t('ins.order.copay')}</dt><dd className="tabular-nums"><bdi dir="ltr">{quote.totals.copay}</bdi></dd></div>
                                <div className="flex justify-between font-semibold"><dt>{t('ins.order.patientPays')}</dt><dd className="tabular-nums" data-testid="patient-share"><bdi dir="ltr">{quote.totals.patient}</bdi></dd></div>
                                {quote.limits.remaining ? <div className="flex justify-between text-[12px]"><dt className="text-ink-3">{t('ins.order.limitLeft')}</dt><dd className="tabular-nums"><bdi dir="ltr">{quote.limits.remaining}</bdi></dd></div> : null}
                            </dl>
                            {quote.warnings.map((w) => <p key={w.code + w.message} role="status" className="mt-2 flex items-start gap-1.5 text-[13px] text-warning"><AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />{w.message}</p>)}
                        </div>
                    ) : null}
                </div>
            ) : null}
            <CoverageSheet open={adding} patientId={patientId} onClose={() => setAdding(false)} onSaved={(id) => { setAdding(false); setVersion((v) => v + 1); onChange({ on: true, coverage: id, preauth: '' }); }} />
        </div>
    );
}
