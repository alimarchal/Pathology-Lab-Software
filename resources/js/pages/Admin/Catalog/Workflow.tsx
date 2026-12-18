import { useCallback, useEffect, useState } from 'react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Card, Select, Skeleton, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { ToggleRow } from '@/components/admin/kit';
import { A } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Wf {
    department_id: string; code: string; name: string; customised: boolean; enter_permission: string; verify_permission: string; approve_permission: string; requires_verification: boolean;
    allow_self_verification: boolean; critical_call_required: boolean; release_requires_payment: boolean; auto_verify_enabled: boolean; auto_verify_rules: { normal_only?: boolean; analyzer_only?: boolean; no_delta_flag?: boolean };
}

/** Per department: who enters, who verifies, who approves and when results may release. Plain switches first; permissions are a choice, never typed. */
export default function Workflow() {
    const { t } = useI18n();
    const [rows, setRows] = useState<Wf[] | null>(null);
    const [perms, setPerms] = useState<string[]>([]);
    const [error, setError] = useState<string | null>(null);
    const load = useCallback(async () => {
        try {
            const r = await api.get<{ data: Wf[]; catalogue: string[] }>(`${A}/catalog/workflow`);
            setRows(r.data);
            setPerms(r.catalogue);
        } catch (e) {
            setError(e instanceof Error ? e.message : t('common.error'));
        }
    }, [t]);
    useEffect(() => { void load(); }, [load]);
    return (
        <AppLayout title={t('ad.settings.i.workflow')} wide>
            <CatalogNav />
            <p className="mb-4 max-w-3xl text-[14px] text-ink-2">{t('ad.wf.intro')}</p>
            <FormAlert message={error} />
            {rows === null ? <Skeleton className="h-64 w-full" /> : (
                <div className="grid grid-cols-1 gap-5 xl:grid-cols-2">
                    {rows.map((r) => <DeptCard key={r.department_id} row={r} perms={perms} onSaved={() => void load()} />)}
                </div>
            )}
        </AppLayout>
    );
}

function DeptCard({ row, perms, onSaved }: { row: Wf; perms: string[]; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const [d, setD] = useState(row);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const dirty = JSON.stringify(d) !== JSON.stringify(row);
    const set = <K extends keyof Wf>(k: K, v: Wf[K]) => setD((x) => ({ ...x, [k]: v }));
    const rules = d.auto_verify_rules ?? {};
    const opts = perms.filter((p) => ['results.enter', 'results.verify', 'results.approve'].includes(p)).map((p) => ({ value: p, label: t(`ad.wf.perm.${p.split('.')[1]}` as MessageKey) }));
    const save = async () => {
        setBusy(true);
        setErrors({});
        try {
            await api.put(`${A}/catalog/workflow/${d.department_id}`, {
                enter_permission: d.enter_permission, verify_permission: d.verify_permission, approve_permission: d.approve_permission, requires_verification: d.requires_verification, allow_self_verification: d.allow_self_verification,
                critical_call_required: d.critical_call_required, release_requires_payment: d.release_requires_payment, auto_verify_enabled: d.auto_verify_enabled, auto_verify_rules: d.auto_verify_enabled ? rules : {},
            });
            toast.success(t('ad.saved'));
            onSaved();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.firstErrors);
            else toast.error(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    const reset = async () => {
        const c = await confirm({ title: t('ad.wf.resetTitle', { name: d.name }), description: t('ad.wf.resetBody'), confirmLabel: t('ad.wf.reset') });
        if (!c.confirmed) return;
        await api.delete(`${A}/catalog/workflow/${d.department_id}`);
        onSaved();
    };
    return (
        <Card className="p-5">
            <div className="mb-3 flex items-center justify-between gap-3">
                <h2 className="text-[16px] font-semibold text-ink">{row.name}</h2>
                <Badge tone={row.customised ? 'accent' : 'neutral'}>{row.customised ? t('ad.wf.custom') : t('ad.wf.default')}</Badge>
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <Select label={t('ad.wf.enter')} value={d.enter_permission} onChange={(e) => set('enter_permission', e.target.value)} options={opts} error={errors.enter_permission} />
                <Select label={t('ad.wf.verify')} value={d.verify_permission} onChange={(e) => set('verify_permission', e.target.value)} options={opts} error={errors.verify_permission} />
                <Select label={t('ad.wf.approve')} value={d.approve_permission} onChange={(e) => set('approve_permission', e.target.value)} options={opts} error={errors.approve_permission} />
            </div>
            <div className="mt-2 divide-y divide-[var(--border)]">
                <ToggleRow label={t('ad.wf.requireVerify')} hint={t('ad.wf.requireVerifyHint')} checked={d.requires_verification} onChange={(v) => set('requires_verification', v)} />
                <ToggleRow label={t('ad.wf.selfVerify')} hint={t('ad.wf.selfVerifyHint')} checked={d.allow_self_verification} onChange={(v) => set('allow_self_verification', v)} />
                <ToggleRow label={t('ad.wf.critical')} hint={t('ad.wf.criticalHint')} checked={d.critical_call_required} onChange={(v) => set('critical_call_required', v)} />
                <ToggleRow label={t('ad.wf.payment')} hint={t('ad.wf.paymentHint')} checked={d.release_requires_payment} onChange={(v) => set('release_requires_payment', v)} />
                <ToggleRow label={t('ad.wf.auto')} hint={t('ad.wf.autoHint')} checked={d.auto_verify_enabled} onChange={(v) => set('auto_verify_enabled', v)} />
            </div>
            {errors.auto_verify_enabled ? <p role="alert" className="text-xs text-danger">{errors.auto_verify_enabled}</p> : null}
            {d.auto_verify_enabled ? (
                <div className="mt-2 rounded-xl bg-surface-2 px-4 py-2">
                    <ToggleRow label={t('ad.wf.autoNormal')} checked={rules.normal_only ?? true} onChange={(v) => set('auto_verify_rules', { ...rules, normal_only: v })} />
                    <ToggleRow label={t('ad.wf.autoAnalyzer')} checked={rules.analyzer_only ?? true} onChange={(v) => set('auto_verify_rules', { ...rules, analyzer_only: v })} />
                    <ToggleRow label={t('ad.wf.autoDelta')} checked={rules.no_delta_flag ?? true} onChange={(v) => set('auto_verify_rules', { ...rules, no_delta_flag: v })} />
                </div>
            ) : null}
            <div className="mt-4 flex flex-wrap justify-end gap-2">
                {row.customised ? <Button variant="ghost" className="me-auto" onClick={() => void reset()}>{t('ad.wf.reset')}</Button> : null}
                <Button onClick={() => { setD(row); setErrors({}); }} disabled={!dirty}>{t('ad.discard')}</Button>
                <Button variant="primary" loading={busy} disabled={!dirty} onClick={() => void save()}>{t('common.save')}</Button>
            </div>
        </Card>
    );
}
