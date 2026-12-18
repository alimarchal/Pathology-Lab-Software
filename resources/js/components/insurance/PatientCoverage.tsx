import { useCallback, useEffect, useState } from 'react';
import { Plus, ShieldCheck } from 'lucide-react';
import { Badge, Button, Card, EmptyState, Input, Select, Sheet } from '@/components/ui';
import { CoverageSheet } from '@/components/insurance/CoverageSheet';
import { Day, Money } from '@/components/insurance/kit';
import { useAct } from '@/lib/insurance';
import { api } from '@/lib/http';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Cov {
    id: string; insurer: string; plan: string; panel: string; policy_no: string; member_no: string; relationship: string; valid_from: string; valid_to: string; status: string;
    usable: boolean; unusable_reason: string | null; remaining_limit: string | null; member_limit: string | null; last_check: { result: string; created_at?: string; checked_at?: string; reference: string | null } | null;
}

/** Coverage tab of the patient profile: every card the patient has, whether it works today, what is left of the limit, and a manual check. */
export function PatientCoverage({ patientId }: { patientId: string }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [rows, setRows] = useState<Cov[] | null>(null);
    const [adding, setAdding] = useState(false);
    const [verify, setVerify] = useState<Cov | null>(null);
    const [v, setV] = useState({ method: 'phone', result: 'active', reference: '', notes: '' });
    const load = useCallback(() => { api.get<{ data: Cov[] }>(`/insurance/patients/${patientId}/coverages`).then((r) => setRows(r.data)).catch(() => setRows([])); }, [patientId]);
    useEffect(load, [load]);
    const { act, busy, errors } = useAct(load);

    const check = async () => { if (verify && (await act('post', `/insurance/coverages/${verify.id}/verify`, { ...v, reference: v.reference || null, notes: v.notes || null }))) setVerify(null); };

    return (
        <Card className="p-5 sm:p-6" data-testid="coverage-tab">
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <h2 className="flex items-center gap-2 text-[15px] font-semibold text-ink"><ShieldCheck className="size-4" aria-hidden />{t('ins.cov.title')}</h2>
                {can('insurance.verify') ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setAdding(true)} data-testid="add-coverage-tab">{t('ins.cov.add')}</Button> : null}
            </div>
            {rows === null ? <p className="text-[14px] text-ink-3">{t('ins.loading')}</p> : rows.length === 0 ? <EmptyState icon={ShieldCheck} title={t('ins.cov.empty')} description={t('ins.cov.emptyHint')} /> : (
                <ul className="grid gap-3 lg:grid-cols-2">
                    {rows.map((c) => (
                        <li key={c.id} className="rounded-2xl p-4 shadow-[0_0_0_1px_var(--border)]">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <div className="min-w-0"><p className="text-[15px] font-semibold text-ink">{c.insurer}</p><p className="text-[13px] text-ink-3">{c.plan} · {c.panel}</p></div>
                                <Badge tone={c.usable ? 'success' : 'danger'} dot>{c.usable ? t('ins.cov.usable') : t('ins.cov.notUsable')}</Badge>
                            </div>
                            <dl className="mt-3 grid grid-cols-2 gap-x-4 gap-y-1.5 text-[13px]">
                                <div><dt className="text-ink-3">{t('ins.cov.member')}</dt><dd><bdi dir="ltr">{c.member_no}</bdi></dd></div>
                                <div><dt className="text-ink-3">{t('ins.cov.policy')}</dt><dd><bdi dir="ltr">{c.policy_no}</bdi></dd></div>
                                <div><dt className="text-ink-3">{t('ins.cov.relationship')}</dt><dd>{t(`ins.rel.${c.relationship}` as MessageKey)}</dd></div>
                                <div><dt className="text-ink-3">{t('ins.cov.valid')}</dt><dd><Day v={c.valid_from} /> - <Day v={c.valid_to} /></dd></div>
                                <div><dt className="text-ink-3">{t('ins.order.limitLeft')}</dt><dd>{c.remaining_limit ? <Money v={c.remaining_limit} /> : t('ins.cov.noLimit')}</dd></div>
                                <div><dt className="text-ink-3">{t('ins.cov.lastCheck')}</dt><dd>{c.last_check ? t(`ins.ver.${c.last_check.result}` as MessageKey) : t('ins.cov.never')}</dd></div>
                            </dl>
                            {!c.usable && c.unusable_reason ? <p role="status" className="mt-2 text-[13px] text-danger">{c.unusable_reason}</p> : null}
                            {can('insurance.verify') ? <Button size="sm" className="mt-3" onClick={() => { setV({ method: 'phone', result: 'active', reference: '', notes: '' }); setVerify(c); }} data-testid="verify-coverage">{t('ins.cov.verify')}</Button> : null}
                        </li>
                    ))}
                </ul>
            )}
            <CoverageSheet open={adding} patientId={patientId} onClose={() => setAdding(false)} onSaved={() => { setAdding(false); load(); }} />
            <Sheet open={verify !== null} onClose={() => setVerify(null)} title={t('ins.cov.verify')} description={t('ins.cov.verifyHint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void check()} data-testid="save-verification">{t('ins.save')}</Button><Button onClick={() => setVerify(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-4">
                    <Select label={t('ins.ver.method')} value={v.method} onChange={(e) => setV({ ...v, method: e.target.value })} options={['phone', 'portal', 'email', 'manual'].map((k) => ({ value: k, label: t(`ins.ver.m.${k}` as MessageKey) }))} />
                    <Select label={t('ins.ver.result')} value={v.result} onChange={(e) => setV({ ...v, result: e.target.value })} options={['active', 'inactive', 'not_found', 'limit_reached'].map((k) => ({ value: k, label: t(`ins.ver.${k}` as MessageKey) }))} />
                    <Input label={t('ins.ver.reference')} hint={t('ins.ver.referenceHint')} value={v.reference} onChange={(e) => setV({ ...v, reference: e.target.value })} error={errors.reference} />
                    <Input label={t('ins.notes')} value={v.notes} onChange={(e) => setV({ ...v, notes: e.target.value })} />
                </div>
            </Sheet>
        </Card>
    );
}
