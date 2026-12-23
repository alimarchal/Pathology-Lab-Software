import { useState } from 'react';
import { FileSignature, Plus, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, EmptyState, Input, Select, Sheet, Tabs, Textarea } from '@/components/ui';
import { AsyncSelect, testLoader, type AsyncOption } from '@/components/form';
import { Day, Facts, Money, Rows, Section, type Col } from '@/components/insurance/kit';
import { amount, useAct } from '@/lib/insurance';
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
    const [current, setCurrent] = useState('');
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
    const panel = panels.find((p) => p.id === current) ?? panels[0];
    const panelRules = rules.filter((r) => r.panel_id === panel?.id);
    const share = (type: string, value: string | null) => (type === 'none' ? t('ins.copay.none') : type === 'percent' ? `${Number(value)}%` : `PKR ${amount(value)}`);
    const editPlan = (pl: Plan) => { if (!panel) return; setErrors({}); setPlanForm({ panel: panel.id, id: pl.id, v: { code: pl.code, name: pl.name, copay_type: pl.copay_type ?? '', copay_value: pl.copay_value ?? '', annual_limit: pl.annual_limit ?? '', per_visit_limit: pl.per_visit_limit ?? '' } }); };
    const limit = (x: string | null) => (x ? <Money v={x} /> : t('ins.cov.noLimit'));
    const planCols: Col<Plan>[] = [
        { key: 'n', header: t('ins.name'), primary: true, cell: (r) => <span className="font-medium">{r.name}</span> },
        { key: 'c', header: t('ins.code'), cell: (r) => <bdi dir="ltr">{r.code}</bdi> },
        { key: 's', header: t('ins.copay'), cell: (r) => (r.copay_type ? share(r.copay_type, r.copay_value) : t('ins.plan.sameAsPanel')) },
        { key: 'y', header: t('ins.limit.year'), end: true, cell: (r) => limit(r.annual_limit) },
        { key: 'v', header: t('ins.limit.visit'), end: true, cell: (r) => limit(r.per_visit_limit) },
        ...(manage ? [{ key: 'x', header: '', end: true, cell: (r: Plan) => <Button size="sm" variant="ghost" onClick={() => editPlan(r)}>{t('ins.edit')}</Button> }] : []),
    ];
    const ruleCols: Col<Rule>[] = [
        { key: 't', header: t('ins.line.item'), primary: true, cell: (r) => r.target ?? '-' },
        { key: 'c', header: t('ins.rules.coverage'), cell: (r) => <Badge tone={r.coverage === 'excluded' ? 'danger' : r.coverage === 'preauth' ? 'warning' : 'success'}>{t(`ins.cov.${r.coverage}` as MessageKey)}</Badge> },
        { key: 'p', header: t('ins.rules.price'), end: true, cell: (r) => (r.contract_price ? <Money v={r.contract_price} /> : '-') },
    ];
    const pv = panelForm?.v;
    const set = (k: string, val: string) => panelForm && setPanelForm({ ...panelForm, v: { ...panelForm.v, [k]: val } });
    const setPlan = (k: string, val: string) => planForm && setPlanForm({ ...planForm, v: { ...planForm.v, [k]: val } });

    return (
        <AppLayout title={insurer.name} crumbs={[{ label: t('ins.nav.group') }, { label: t('ins.insurers.title'), href: '/insurance/insurers' }, { label: insurer.name }]}
            subtitle={<span className="flex flex-wrap items-center gap-x-2 gap-y-1"><Badge tone={insurer.is_active ? 'success' : 'neutral'}>{insurer.is_active ? t('ins.active') : t('ins.inactive')}</Badge><span><bdi dir="ltr">{insurer.code}</bdi> · {t(`ins.kind.${insurer.kind}` as MessageKey)}{insurer.contact_person ? ` · ${insurer.contact_person}` : ''}</span></span>}
            actions={manage ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => openPanel()} data-testid="add-panel">{t('ins.panel.add')}</Button> : undefined}>
            {panels.length > 1 ? <div className="mb-4 [&_[role=tab]]:shrink-0 [&_[role=tab]]:whitespace-nowrap"><Tabs items={panels.map((p) => ({ key: p.id, label: p.name }))} value={panel?.id ?? ''} onChange={setCurrent} /></div> : null}
            {panel ? (
                <>
                    <Section padded title={`${panel.name} (${panel.code})`} action={manage ? <Button size="sm" onClick={() => openPanel(panel)}>{t('ins.edit')}</Button> : undefined}>
                        <Facts items={[
                            { label: t('ins.panel.valid'), value: <><Day v={panel.effective_from} /> - {panel.effective_to ? <Day v={panel.effective_to} /> : t('ins.open')}</> },
                            { label: t('ins.panel.pricing'), value: `${panel.price_list_id ? (price_lists.find((l) => l.id === panel.price_list_id)?.name ?? '') : t('ins.panel.standardPrices')}${Number(panel.discount_percent) > 0 ? ` -${Number(panel.discount_percent)}%` : ''}` },
                            { label: t('ins.copay'), value: share(panel.copay_type, panel.copay_value) },
                            { label: t('ins.panel.preauth'), value: `${pol(panel.preauth_policy)}${panel.preauth_policy === 'threshold' ? ` (PKR ${amount(panel.preauth_threshold)})` : ''}` },
                            { label: t('ins.panel.credit'), value: panel.credit_period_days },
                            { label: t('ins.panel.window'), value: `${panel.submission_window_days} · ${t(`ins.cadence.${panel.submission_cadence}` as MessageKey)}` },
                            ...(panel.terms ? [{ label: t('ins.panel.terms'), value: panel.terms }] : []),
                        ]} />
                    </Section>
                    <Section title={t('ins.plans')} action={manage ? <Button size="sm" onClick={() => { setErrors({}); setPlanForm({ panel: panel.id, id: null, v: blankPlan() }); }} data-testid={`add-plan-${panel.code}`}>{t('ins.plan.add')}</Button> : undefined}>
                        {panel.plans.length === 0 ? <p className="px-4 py-4 text-[13px] text-ink-3 sm:px-6">{t('ins.plan.empty')}</p> : <Rows cols={planCols} rows={panel.plans} rowKey={(r) => r.id} label={t('ins.plans')} />}
                    </Section>
                    <Section title={t('ins.rules')} action={manage ? <Button size="sm" onClick={() => openRules(panel.id)} data-testid={`rules-${panel.code}`}>{t('ins.edit')}</Button> : undefined}>
                        {panelRules.length === 0 ? <p className="px-4 py-4 text-[13px] text-ink-3 sm:px-6">{t('ins.rules.none')}</p> : <Rows cols={ruleCols} rows={panelRules} rowKey={(r) => r.id} label={t('ins.rules')} />}
                    </Section>
                </>
            ) : <Card><EmptyState icon={FileSignature} title={t('ins.panel.empty')} description={t('ins.panel.emptyHint')} /></Card>}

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
