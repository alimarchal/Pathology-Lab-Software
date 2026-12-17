import { useEffect, useState } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { AsyncSelect, FormAlert } from '@/components/form';
import { Button, Input, Select, useToast } from '@/components/ui';
import { A, adminTestLoader, useLookup, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

interface Rule {
    id?: string;
    scope: 'all' | 'department' | 'test';
    department_id: string | null;
    test_id: string | null;
    test?: string | null;
    rate_type: 'percent' | 'fixed';
    rate: string;
    basis: 'net' | 'gross';
    effective_from: string | null;
    effective_to: string | null;
    is_active: boolean;
}

const blank = (): Rule => ({ scope: 'all', department_id: null, test_id: null, rate_type: 'percent', rate: '10', basis: 'net', effective_from: null, effective_to: null, is_active: true });

/** Commission rules of one referrer: the most specific active rule (test > department > all) applies when an invoice is paid. */
export function ReferrerRules({ referrerId }: { referrerId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const departments = useLookup('departments');
    const [rules, setRules] = useState<Rule[] | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const editable = can('referrers.update');

    useEffect(() => {
        void api.get<Envelope<{ rules: Rule[] }>>(`${A}/referrers/${referrerId}/rules`).then((r) => setRules(r.data.rules)).catch((e: unknown) => setError(e instanceof Error ? e.message : t('common.error')));
    }, [referrerId, t]);

    const patch = (i: number, p: Partial<Rule>) => setRules((rs) => (rs ?? []).map((r, k) => (k === i ? { ...r, ...p } : r)));
    const save = async () => {
        setSaving(true);
        setErrors({});
        setError(null);
        try {
            const res = await api.put<Envelope<{ rules: Rule[] }>>(`${A}/referrers/${referrerId}/rules`, { rules });
            setRules(res.data.rules);
            toast.success(t('ad.rules.saved'));
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.firstErrors);
            else setError(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setSaving(false);
        }
    };
    return (
        <section aria-labelledby="rules-h" className="rounded-xl bg-surface-2 p-4">
            <h3 id="rules-h" className="text-[15px] font-semibold text-ink">{t('ad.rules.title')}</h3>
            <p className="mb-3 text-[13px] text-ink-3">{t('ad.rules.hint')}</p>
            <FormAlert message={error} />
            {rules === null ? null : rules.length === 0 ? <p className="py-2 text-[13px] text-ink-3">{t('ad.rules.none')}</p> : (
                <ul className="flex flex-col gap-3">
                    {rules.map((r, i) => (
                        <li key={r.id ?? `n${i}`} className="grid grid-cols-2 gap-3 rounded-xl bg-surface p-3 shadow-sm">
                            <Select label={t('ad.rules.scope')} value={r.scope} disabled={!editable} onChange={(e) => patch(i, { scope: e.target.value as Rule['scope'], department_id: null, test_id: null })}
                                options={[{ value: 'all', label: t('ad.rules.scope.all') }, { value: 'department', label: t('ad.rules.scope.department') }, { value: 'test', label: t('ad.rules.scope.test') }]} />
                            {r.scope === 'department' ? (
                                <Select label={t('ad.f.department')} value={r.department_id ?? ''} disabled={!editable} error={errors[`rules.${i}.department_id`]} onChange={(e) => patch(i, { department_id: e.target.value || null })}
                                    options={[{ value: '', label: t('ad.choose') }, ...departments.rows.map((d) => ({ value: d.id, label: d.name }))]} />
                            ) : r.scope === 'test' ? (
                                <AsyncSelect label={t('ad.rules.test')} value={r.test_id ? { value: r.test_id, label: r.test ?? r.test_id } : null} loader={adminTestLoader} minChars={1} error={errors[`rules.${i}.test_id`]} disabled={!editable}
                                    onChange={(o) => patch(i, { test_id: o?.value ?? null, test: o?.label ?? null })} />
                            ) : <div />}
                            <Select label={t('ad.rules.type')} value={r.rate_type} disabled={!editable} onChange={(e) => patch(i, { rate_type: e.target.value as Rule['rate_type'] })}
                                options={[{ value: 'percent', label: t('ad.rules.percent') }, { value: 'fixed', label: t('ad.rules.fixed') }]} />
                            <Input label={t('ad.rules.rate')} type="number" step="any" min="0" value={r.rate} disabled={!editable} error={errors[`rules.${i}.rate`]} onChange={(e) => patch(i, { rate: e.target.value })} />
                            <Select label={t('ad.rules.basis')} value={r.basis} disabled={!editable} onChange={(e) => patch(i, { basis: e.target.value as Rule['basis'] })}
                                options={[{ value: 'net', label: t('ad.rules.net') }, { value: 'gross', label: t('ad.rules.gross') }]} />
                            <Select label={t('ad.status')} value={r.is_active ? '1' : '0'} disabled={!editable} onChange={(e) => patch(i, { is_active: e.target.value === '1' })}
                                options={[{ value: '1', label: t('ad.active') }, { value: '0', label: t('ad.inactive') }]} />
                            <Input label={t('ad.f.validFrom')} type="date" value={r.effective_from ?? ''} disabled={!editable} onChange={(e) => patch(i, { effective_from: e.target.value || null })} />
                            <Input label={t('ad.f.validTo')} type="date" value={r.effective_to ?? ''} disabled={!editable} error={errors[`rules.${i}.effective_to`]} onChange={(e) => patch(i, { effective_to: e.target.value || null })} />
                            {editable ? <div className="col-span-2 flex justify-end"><Button variant="ghost" size="sm" className="text-danger" icon={<Trash2 className="size-4" aria-hidden />} onClick={() => setRules((rs) => (rs ?? []).filter((_, k) => k !== i))}>{t('ad.remove')}</Button></div> : null}
                        </li>
                    ))}
                </ul>
            )}
            {editable ? (
                <div className="mt-3 flex flex-wrap gap-2">
                    <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => setRules((rs) => [...(rs ?? []), blank()])}>{t('ad.rules.add')}</Button>
                    <Button size="sm" variant="primary" loading={saving} onClick={() => void save()}>{t('ad.rules.save')}</Button>
                </div>
            ) : null}
        </section>
    );
}
