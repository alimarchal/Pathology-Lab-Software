import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, EmptyState, Input, Select, Sheet, Textarea } from '@/components/ui';
import { AsyncSelect, testLoader, type AsyncOption } from '@/components/form';
import { Day, HeaderAction, Section } from '@/components/insurance/kit';
import { useAct } from '@/lib/insurance';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Plan { id: string; code: string; name: string; copay_type: string | null; copay_value: string | null; annual_limit: string | null; per_visit_limit: string | null; is_active: boolean }
interface Panel {
    id: string; code: string; name: string; effective_from: string; effective_to: string | null; price_list_id: string | null; discount_percent: string; copay_type: string; copay_value: string; copay_cap: string | null;
    preauth_policy: string; preauth_threshold: string | null; credit_period_days: number; submission_window_days: number; submission_cadence: string; terms: string | null; is_active: boolean; plans: Plan[];
}
interface Rule { id: string; panel_id: string; test_id: string | null; package_id: string | null; department_id: string | null; coverage: string; contract_price: string | null; note: string | null; target: string | null; target_type: string }
interface Props { insurer: { id: string; code: string; name: string; kind: string; contact_person: string | null; is_active: boolean }; panels: Panel[]; rules: Rule[]; price_lists: Array<{ id: string; name: string }> }

const today = () => new Date().toISOString().slice(0, 10);
const blankPanel = () => ({ code: '', name: '', effective_from: today(), effective_to: '', price_list_id: '', discount_percent: '0', copay_type: 'none', copay_value: '0', preauth_policy: 'per_test', preauth_threshold: '', credit_period_days: '30', submission_window_days: '30', submission_cadence: 'monthly', terms: '' });
const blankPlan = () => ({ code: '', name: '', copay_type: '', copay_value: '', annual_limit: '', per_visit_limit: '' });

export default function InsurerShow({ insurer, panels, rules, price_lists }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const manage = can('insurance.manage');
    const { act, busy, errors, setErrors } = useAct();
    const [panelForm, setPanelForm] = useState<null | { id: string | null; v: ReturnType<typeof blankPanel> }>(null);
    const [planForm, setPlanForm] = useState<null | { panel: string; id: string | null; v: ReturnType<typeof blankPlan> }>(null);
    const [ruleFor, setRuleFor] = useState<string | null>(null);
    const [draft, setDraft] = useState<Array<{ type: string; id: string; name: string; coverage: string; contract_price: string }>>([]);
    const [pick, setPick] = useState<AsyncOption | null>(null);

    const pol = (x: string) => t(`ins.preauth.${x}` as MessageKey);
    const openPanel = (p?: Panel) => { setErrors({}); setPanelForm(p ? { id: p.id, v: { code: p.code, name: p.name, effective_from: p.effective_from.slice(0, 10), effective_to: p.effective_to?.slice(0, 10) ?? '', price_list_id: p.price_list_id ?? '', discount_percent: p.discount_percent, copay_type: p.copay_type, copay_value: p.copay_value, preauth_policy: p.preauth_policy, preauth_threshold: p.preauth_threshold ?? '', credit_period_days: String(p.credit_period_days), submission_window_days: String(p.submission_window_days), submission_cadence: p.submission_cadence, terms: p.terms ?? '' } } : { id: null, v: blankPanel() }); };
    const savePanel = async () => {
        if (!panelForm) return;
        const v = panelForm.v;
        const body = { ...v, effective_to: v.effective_to || null, price_list_id: v.price_list_id || null, preauth_threshold: v.preauth_policy === 'threshold' ? v.preauth_threshold : null, terms: v.terms || null };
        if (await act(panelForm.id ? 'put' : 'post', panelForm.id ? `/insurance/panels/${panelForm.id}` : `/insurance/insurers/${insurer.id}/panels`, body)) setPanelForm(null);
    };
    const savePlan = async () => {
        if (!planForm) return;
        const v = planForm.v;
        const body = { code: v.code, name: v.name, copay_type: v.copay_type || null, copay_value: v.copay_type ? v.copay_value || '0' : null, annual_limit: v.annual_limit || null, per_visit_limit: v.per_visit_limit || null };
        if (await act(planForm.id ? 'put' : 'post', planForm.id ? `/insurance/plans/${planForm.id}` : `/insurance/panels/${planForm.panel}/plans`, body)) setPlanForm(null);
    };
    const openRules = (panelId: string) => {
        setRuleFor(panelId);
        setDraft(rules.filter((r) => r.panel_id === panelId).map((r) => ({ type: r.target_type, id: (r.test_id ?? r.package_id ?? r.department_id) as string, name: r.target ?? '', coverage: r.coverage, contract_price: r.contract_price ?? '' })));
    };
    const saveRules = async () => {
        if (await act('put', `/insurance/panels/${ruleFor}/rules`, { rules: draft.map((d) => ({ type: d.type, id: d.id, coverage: d.coverage, contract_price: d.contract_price || null })) })) setRuleFor(null);
    };
    const rulesOf = (id: string) => rules.filter((r) => r.panel_id === id);
    const pv = panelForm?.v;
    const set = (k: string, val: string) => panelForm && setPanelForm({ ...panelForm, v: { ...panelForm.v, [k]: val } });
    const setPlan = (k: string, val: string) => planForm && setPlanForm({ ...planForm, v: { ...planForm.v, [k]: val } });

    return (
        <AppLayout title={insurer.name} crumbs={[{ label: t('ins.insurers.title'), href: '/insurance/insurers' }, { label: insurer.name }]}
            actions={manage ? <HeaderAction label={t('ins.panel.add')} icon={<Plus className="size-4" aria-hidden />} onClick={() => openPanel()} data-testid="add-panel" /> : undefined}>
            <p className="mb-4 text-[14px] text-ink-2"><bdi dir="ltr">{insurer.code}</bdi> · {t(`ins.kind.${insurer.kind}` as MessageKey)}{insurer.contact_person ? ` · ${insurer.contact_person}` : ''} <Badge tone={insurer.is_active ? 'success' : 'neutral'}>{insurer.is_active ? t('ins.active') : t('ins.inactive')}</Badge></p>

            {panels.length === 0 ? <Section title={t('ins.panels')}><EmptyState icon={Plus} title={t('ins.panel.empty')} description={t('ins.panel.emptyHint')} /></Section> : null}
            {panels.map((p) => (
                <Section key={p.id} title={`${p.name} (${p.code})`} action={manage ? <span className="flex gap-2"><Button size="sm" onClick={() => openPanel(p)}>{t('ins.edit')}</Button><Button size="sm" onClick={() => openRules(p.id)} data-testid={`rules-${p.code}`}>{t('ins.rules.edit')}</Button></span> : undefined}>
                    <dl className="grid gap-x-6 gap-y-2 text-[14px] sm:grid-cols-2 lg:grid-cols-3">
                        <div><dt className="text-[12px] text-ink-3">{t('ins.panel.valid')}</dt><dd><Day v={p.effective_from} /> - {p.effective_to ? <Day v={p.effective_to} /> : t('ins.open')}</dd></div>
                        <div><dt className="text-[12px] text-ink-3">{t('ins.panel.pricing')}</dt><dd>{p.price_list_id ? price_lists.find((l) => l.id === p.price_list_id)?.name : t('ins.panel.standardPrices')}{Number(p.discount_percent) > 0 ? ` -${Number(p.discount_percent)}%` : ''}</dd></div>
                        <div><dt className="text-[12px] text-ink-3">{t('ins.copay')}</dt><dd>{p.copay_type === 'none' ? t('ins.copay.none') : p.copay_type === 'percent' ? `${Number(p.copay_value)}%` : `PKR ${Number(p.copay_value)}`}</dd></div>
                        <div><dt className="text-[12px] text-ink-3">{t('ins.panel.preauth')}</dt><dd>{pol(p.preauth_policy)}{p.preauth_policy === 'threshold' ? ` (PKR ${Number(p.preauth_threshold)})` : ''}</dd></div>
                        <div><dt className="text-[12px] text-ink-3">{t('ins.panel.credit')}</dt><dd>{t('ins.nDays', { n: p.credit_period_days })}</dd></div>
                        <div><dt className="text-[12px] text-ink-3">{t('ins.panel.window')}</dt><dd>{t('ins.nDays', { n: p.submission_window_days })} · {t(`ins.cadence.${p.submission_cadence}` as MessageKey)}</dd></div>
                    </dl>
                    <h3 className="mt-5 mb-2 text-[13px] font-semibold text-ink-3 uppercase">{t('ins.plans')}</h3>
                    {p.plans.length === 0 ? <p className="text-[13px] text-ink-3">{t('ins.plan.empty')}</p> : (
                        <ul className="divide-y divide-line">
                            {p.plans.map((pl) => (
                                <li key={pl.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-[14px]">
                                    <span><span className="font-medium">{pl.name}</span> <bdi dir="ltr" className="text-ink-3">{pl.code}</bdi>{pl.annual_limit ? ` · ${t('ins.limit.year')} PKR ${Number(pl.annual_limit)}` : ''}</span>
                                    {manage ? <Button size="sm" variant="ghost" onClick={() => { setErrors({}); setPlanForm({ panel: p.id, id: pl.id, v: { code: pl.code, name: pl.name, copay_type: pl.copay_type ?? '', copay_value: pl.copay_value ?? '', annual_limit: pl.annual_limit ?? '', per_visit_limit: pl.per_visit_limit ?? '' } }); }}>{t('ins.edit')}</Button> : null}
                                </li>
                            ))}
                        </ul>
                    )}
                    {manage ? <Button size="sm" className="mt-3" icon={<Plus className="size-3.5" aria-hidden />} onClick={() => { setErrors({}); setPlanForm({ panel: p.id, id: null, v: blankPlan() }); }} data-testid={`add-plan-${p.code}`}>{t('ins.plan.add')}</Button> : null}
                    {rulesOf(p.id).length > 0 ? (
                        <>
                            <h3 className="mt-5 mb-2 text-[13px] font-semibold text-ink-3 uppercase">{t('ins.rules')}</h3>
                            <ul className="flex flex-wrap gap-2">{rulesOf(p.id).map((r) => <li key={r.id} className={`max-w-full rounded-2xl px-2.5 py-1 text-xs font-medium break-words ${r.coverage === 'excluded' ? 'bg-danger-soft text-danger' : r.coverage === 'preauth' ? 'bg-warning-soft text-warning' : 'bg-success-soft text-success'}`}>{r.target} · {t(`ins.cov.${r.coverage}` as MessageKey)}{r.contract_price ? ` · PKR ${Number(r.contract_price)}` : ''}</li>)}</ul>
                        </>
                    ) : null}
                </Section>
            ))}
            <p className="text-[13px]"><Link href="/insurance/insurers" className="text-accent hover:underline">{t('ins.back')}</Link></p>

            <Sheet open={panelForm !== null} onClose={() => setPanelForm(null)} title={panelForm?.id ? t('ins.panel.edit') : t('ins.panel.add')} description={t('ins.panel.hint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void savePanel()} data-testid="save-panel">{t('ins.save')}</Button><Button onClick={() => setPanelForm(null)}>{t('ins.cancel')}</Button></div>}>
                {pv ? (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Input label={t('ins.name')} required value={pv.name} onChange={(e) => set('name', e.target.value)} error={errors.name} className="" />
                        <Input label={t('ins.code')} required value={pv.code} onChange={(e) => set('code', e.target.value)} error={errors.code} />
                        <Input type="date" label={t('ins.panel.from')} required value={pv.effective_from} onChange={(e) => set('effective_from', e.target.value)} error={errors.effective_from} />
                        <Input type="date" label={t('ins.panel.to')} hint={t('ins.panel.toHint')} value={pv.effective_to} onChange={(e) => set('effective_to', e.target.value)} error={errors.effective_to} />
                        <Select label={t('ins.panel.priceList')} hint={t('ins.panel.priceListHint')} value={pv.price_list_id} onChange={(e) => set('price_list_id', e.target.value)} options={[{ value: '', label: t('ins.panel.standardPrices') }, ...price_lists.map((l) => ({ value: l.id, label: l.name }))]} error={errors.price_list_id} />
                        <Input type="number" min={0} max={100} step="0.01" label={t('ins.panel.discount')} hint={t('ins.panel.discountHint')} value={pv.discount_percent} onChange={(e) => set('discount_percent', e.target.value)} error={errors.discount_percent} />
                        <Select label={t('ins.copay.type')} value={pv.copay_type} onChange={(e) => set('copay_type', e.target.value)} options={['none', 'percent', 'fixed'].map((k) => ({ value: k, label: t(`ins.copay.${k}` as MessageKey) }))} error={errors.copay_type} />
                        <Input type="number" min={0} step="0.01" label={t('ins.copay.value')} disabled={pv.copay_type === 'none'} value={pv.copay_value} onChange={(e) => set('copay_value', e.target.value)} error={errors.copay_value} />
                        <Select label={t('ins.panel.preauth')} hint={t('ins.panel.preauthHint')} value={pv.preauth_policy} onChange={(e) => set('preauth_policy', e.target.value)} options={['never', 'per_test', 'always', 'threshold'].map((k) => ({ value: k, label: pol(k) }))} error={errors.preauth_policy} />
                        {pv.preauth_policy === 'threshold' ? <Input type="number" min={0} label={t('ins.panel.threshold')} value={pv.preauth_threshold} onChange={(e) => set('preauth_threshold', e.target.value)} error={errors.preauth_threshold} /> : <span />}
                        <Input type="number" min={0} max={365} label={t('ins.panel.credit')} hint={t('ins.panel.creditHint')} value={pv.credit_period_days} onChange={(e) => set('credit_period_days', e.target.value)} error={errors.credit_period_days} />
                        <Input type="number" min={1} max={365} label={t('ins.panel.window')} hint={t('ins.panel.windowHint')} value={pv.submission_window_days} onChange={(e) => set('submission_window_days', e.target.value)} error={errors.submission_window_days} />
                        <Select label={t('ins.panel.cadence')} value={pv.submission_cadence} onChange={(e) => set('submission_cadence', e.target.value)} options={['per_claim', 'weekly', 'monthly'].map((k) => ({ value: k, label: t(`ins.cadence.${k}` as MessageKey) }))} error={errors.submission_cadence} />
                        <Textarea className="sm:col-span-2" label={t('ins.panel.terms')} value={pv.terms} onChange={(e) => set('terms', e.target.value)} error={errors.terms} />
                    </div>
                ) : null}
            </Sheet>

            <Sheet open={planForm !== null} onClose={() => setPlanForm(null)} title={planForm?.id ? t('ins.plan.edit') : t('ins.plan.add')} description={t('ins.plan.hint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void savePlan()} data-testid="save-plan">{t('ins.save')}</Button><Button onClick={() => setPlanForm(null)}>{t('ins.cancel')}</Button></div>}>
                {planForm ? (
                    <div className="flex flex-col gap-4">
                        <Input label={t('ins.name')} required value={planForm.v.name} onChange={(e) => setPlan('name', e.target.value)} error={errors.name} />
                        <Input label={t('ins.code')} required value={planForm.v.code} onChange={(e) => setPlan('code', e.target.value)} error={errors.code} />
                        <Select label={t('ins.plan.copay')} hint={t('ins.plan.copayHint')} value={planForm.v.copay_type} onChange={(e) => setPlan('copay_type', e.target.value)} options={[{ value: '', label: t('ins.plan.sameAsPanel') }, ...['none', 'percent', 'fixed'].map((k) => ({ value: k, label: t(`ins.copay.${k}` as MessageKey) }))]} error={errors.copay_type} />
                        {planForm.v.copay_type ? <Input type="number" min={0} step="0.01" label={t('ins.copay.value')} value={planForm.v.copay_value} onChange={(e) => setPlan('copay_value', e.target.value)} error={errors.copay_value} /> : null}
                        <Input type="number" min={0} label={t('ins.limit.year')} hint={t('ins.limit.yearHint')} value={planForm.v.annual_limit} onChange={(e) => setPlan('annual_limit', e.target.value)} error={errors.annual_limit} />
                        <Input type="number" min={0} label={t('ins.limit.visit')} value={planForm.v.per_visit_limit} onChange={(e) => setPlan('per_visit_limit', e.target.value)} error={errors.per_visit_limit} />
                    </div>
                ) : null}
            </Sheet>

            <Sheet open={ruleFor !== null} onClose={() => setRuleFor(null)} title={t('ins.rules.edit')} description={t('ins.rules.hint')}
                footer={<div className="flex gap-2"><Button variant="primary" loading={busy} onClick={() => void saveRules()} data-testid="save-rules">{t('ins.save')}</Button><Button onClick={() => setRuleFor(null)}>{t('ins.cancel')}</Button></div>}>
                <div className="flex flex-col gap-3">
                    <AsyncSelect label={t('ins.rules.addTest')} value={pick} onChange={(o) => { if (o) { setDraft((d) => (d.some((x) => x.id === o.value) ? d : [...d, { type: 'test', id: o.value, name: o.label, coverage: 'excluded', contract_price: '' }])); setPick(null); } else setPick(null); }} loader={testLoader} placeholder={t('ins.rules.search')} />
                    {draft.length === 0 ? <p className="text-[13px] text-ink-3">{t('ins.rules.none')}</p> : draft.map((d, i) => (
                        <div key={d.id} className="grid grid-cols-[1fr_auto] items-end gap-2 rounded-xl bg-hover p-3">
                            <p className="col-span-2 text-[14px] font-medium">{d.name}</p>
                            <div className="grid gap-2 sm:grid-cols-2">
                                <Select label={t('ins.rules.coverage')} value={d.coverage} onChange={(e) => setDraft(draft.map((x, j) => (j === i ? { ...x, coverage: e.target.value } : x)))} options={['covered', 'excluded', 'preauth'].map((k) => ({ value: k, label: t(`ins.cov.${k}` as MessageKey) }))} />
                                <Input type="number" min={0} label={t('ins.rules.price')} hint={t('ins.rules.priceHint')} value={d.contract_price} onChange={(e) => setDraft(draft.map((x, j) => (j === i ? { ...x, contract_price: e.target.value } : x)))} />
                            </div>
                            <Button variant="ghost" aria-label={t('ins.remove')} icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setDraft(draft.filter((_, j) => j !== i))} />
                        </div>
                    ))}
                </div>
            </Sheet>
        </AppLayout>
    );
}
