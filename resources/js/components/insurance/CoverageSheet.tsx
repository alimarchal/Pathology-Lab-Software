import { useEffect, useState } from 'react';
import { Button, Input, Select, Sheet } from '@/components/ui';
import { KINDS, useAct } from '@/lib/insurance';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface InsurerRow { id: string; name: string; is_active: boolean }
interface PanelRow { id: string; name: string; effective_from: string; effective_to: string | null; is_active: boolean; plans: Array<{ id: string; name: string; is_active: boolean }> }

const today = () => new Date().toISOString().slice(0, 10);
const nextYear = () => { const d = new Date(); d.setFullYear(d.getFullYear() + 1); d.setDate(d.getDate() - 1); return d.toISOString().slice(0, 10); };
void KINDS;

/** Add a patient's insurance card: pick insurer and plan, then type what is printed on the card. Used at the order counter and on the patient profile. */
export function CoverageSheet({ open, patientId, onClose, onSaved }: { open: boolean; patientId: string; onClose: () => void; onSaved: (coverageId: string) => void }) {
    const { t } = useI18n();
    const { act, busy, errors, setErrors } = useAct(() => undefined);
    const [insurers, setInsurers] = useState<InsurerRow[]>([]);
    const [panels, setPanels] = useState<PanelRow[]>([]);
    const [f, setF] = useState({ insurer_id: '', plan_id: '', policy_no: '', member_no: '', relationship: 'self', holder_name: '', employee_id: '', valid_from: today(), valid_to: nextYear() });
    const set = (k: string, v: string) => setF((x) => ({ ...x, [k]: v }));

    useEffect(() => {
        if (!open) return;
        setErrors({});
        api.get<{ insurers: InsurerRow[] }>('/insurance/insurers').then((r) => setInsurers(r.insurers.filter((i) => i.is_active))).catch(() => setInsurers([]));
    }, [open, setErrors]);
    useEffect(() => {
        setPanels([]);
        set('plan_id', '');
        if (!f.insurer_id) return;
        api.get<{ panels: PanelRow[] }>(`/insurance/insurers/${f.insurer_id}`).then((r) => setPanels(r.panels.filter((p) => p.is_active))).catch(() => setPanels([]));
    }, [f.insurer_id]);

    const plans = panels.flatMap((p) => p.plans.filter((x) => x.is_active).map((x) => ({ value: x.id, label: `${x.name} (${p.name})` })));

    const save = async () => {
        let created = '';
        const ok = await act('post', `/insurance/patients/${patientId}/coverages`, { ...f, insurer_id: undefined, holder_name: f.holder_name || null, employee_id: f.employee_id || null, is_primary: true }, (r) => { created = (r as { data?: { id?: string } })?.data?.id ?? ''; });
        if (ok) onSaved(created);
    };

    return (
        <Sheet open={open} onClose={onClose} title={t('ins.cov.add')} description={t('ins.cov.addHint')}
            footer={<div className="flex gap-2"><Button variant="primary" loading={busy} disabled={!f.plan_id} onClick={() => void save()} data-testid="save-coverage">{t('ins.save')}</Button><Button onClick={onClose}>{t('ins.cancel')}</Button></div>}>
            <div className="grid gap-4 sm:grid-cols-2">
                {insurers.length === 0 ? <p className="text-[13px] text-warning sm:col-span-2">{t('ins.cov.noInsurers')}</p> : null}
                <Select label={t('ins.insurer')} required value={f.insurer_id} onChange={(e) => set('insurer_id', e.target.value)} options={[{ value: '', label: t('ins.choose') }, ...insurers.map((i) => ({ value: i.id, label: i.name }))]} data-testid="cov-insurer" />
                <Select label={t('ins.cov.plan')} required value={f.plan_id} onChange={(e) => set('plan_id', e.target.value)} options={[{ value: '', label: t('ins.choose') }, ...plans]} error={errors.plan_id} data-testid="cov-plan" />
                <Input label={t('ins.cov.policy')} required hint={t('ins.cov.policyHint')} value={f.policy_no} onChange={(e) => set('policy_no', e.target.value)} error={errors.policy_no} data-testid="cov-policy" />
                <Input label={t('ins.cov.member')} required hint={t('ins.cov.memberHint')} value={f.member_no} onChange={(e) => set('member_no', e.target.value)} error={errors.member_no} data-testid="cov-member" />
                <Select label={t('ins.cov.relationship')} value={f.relationship} onChange={(e) => set('relationship', e.target.value)} options={['self', 'spouse', 'child', 'parent', 'sibling', 'other'].map((k) => ({ value: k, label: t(`ins.rel.${k}` as MessageKey) }))} error={errors.relationship} />
                <Input label={t('ins.cov.holder')} hint={t('ins.cov.holderHint')} value={f.holder_name} onChange={(e) => set('holder_name', e.target.value)} error={errors.holder_name} />
                <Input type="date" label={t('ins.cov.from')} required value={f.valid_from} onChange={(e) => set('valid_from', e.target.value)} error={errors.valid_from} />
                <Input type="date" label={t('ins.cov.to')} required value={f.valid_to} onChange={(e) => set('valid_to', e.target.value)} error={errors.valid_to} />
                <Input label={t('ins.cov.employee')} value={f.employee_id} onChange={(e) => set('employee_id', e.target.value)} error={errors.employee_id} />
            </div>
        </Sheet>
    );
}
