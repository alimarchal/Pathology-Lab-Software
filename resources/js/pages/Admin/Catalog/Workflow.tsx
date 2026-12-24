import { useCallback, useEffect, useState } from 'react';
import { RotateCcw, SlidersHorizontal } from 'lucide-react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { RowActions } from '@/components/datalist/RowActions';
import { FormAlert, useConfirm } from '@/components/form';
import { Badge, Button, Card, Select, Sheet, Skeleton, Switch, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { ToggleRow } from '@/components/admin/kit';
import { A } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

type Rules = { normal_only?: boolean; analyzer_only?: boolean; no_delta_flag?: boolean };
interface Wf {
    department_id: string; code: string; name: string; customised: boolean; enter_permission: string; verify_permission: string; approve_permission: string; requires_verification: boolean;
    allow_self_verification: boolean; critical_call_required: boolean; release_requires_payment: boolean; auto_verify_enabled: boolean; auto_verify_rules: Rules;
}
type Flag = 'requires_verification' | 'allow_self_verification' | 'release_requires_payment';

/** The rules a lab switches per department. The phone call for a critical value is not one of them: the server always demands it. */
const FLAGS: ReadonlyArray<{ key: Flag; label: MessageKey }> = [
    { key: 'requires_verification', label: 'rng.wf.check' },
    { key: 'allow_self_verification', label: 'rng.wf.self' },
    { key: 'release_requires_payment', label: 'rng.wf.paid' },
];

const put = (d: Wf) => api.put(`${A}/catalog/workflow/${d.department_id}`, {
    enter_permission: d.enter_permission, verify_permission: d.verify_permission, approve_permission: d.approve_permission, requires_verification: d.requires_verification, allow_self_verification: d.allow_self_verification,
    critical_call_required: d.critical_call_required, release_requires_payment: d.release_requires_payment, auto_verify_enabled: d.auto_verify_enabled, auto_verify_rules: d.auto_verify_enabled ? d.auto_verify_rules : {},
});

/** One row per department: the everyday rules are switches that save at once; who does what and automatic approval sit in the row's sheet. */
export default function Workflow() {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const [rows, setRows] = useState<Wf[] | null>(null);
    const [perms, setPerms] = useState<string[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [editing, setEditing] = useState<Wf | null>(null);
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

    const flip = async (row: Wf, key: Flag, value: boolean) => {
        setBusy(row.department_id);
        try {
            await put({ ...row, [key]: value });
            toast.success(t('ad.saved'));
            await load();
        } catch (e) {
            toast.error(e instanceof HttpError ? (Object.values(e.firstErrors)[0] ?? e.message) : t('common.error'));
        } finally {
            setBusy(null);
        }
    };
    const reset = async (row: Wf) => {
        const c = await confirm({ title: t('ad.wf.resetTitle', { name: row.name }), description: t('ad.wf.resetBody'), confirmLabel: t('ad.wf.reset') });
        if (!c.confirmed) return;
        try {
            await api.delete(`${A}/catalog/workflow/${row.department_id}`);
            toast.success(t('ad.saved'));
            await load();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : t('common.error'));
        }
    };
    const actions = (r: Wf) => [
        { key: 'edit', label: t('rng.wf.edit'), icon: <SlidersHorizontal className="size-4 text-ink-3" aria-hidden />, onClick: () => setEditing(r) },
        { key: 'reset', label: t('ad.wf.reset'), icon: <RotateCcw className="size-4 text-ink-3" aria-hidden />, onClick: () => void reset(r), hidden: !r.customised },
    ];
    const toggle = (r: Wf, f: { key: Flag; label: MessageKey }) => <Switch checked={r[f.key]} disabled={busy === r.department_id} label={`${r.name}: ${t(f.label)}`} onChange={(v) => void flip(r, f.key, v)} />;
    const auto = (r: Wf) => <Badge tone={r.auto_verify_enabled ? 'accent' : 'neutral'}>{r.auto_verify_enabled ? t('ad.on') : t('ad.off')}</Badge>;
    const th = 'border-b border-line px-3 py-2.5 text-xs font-medium text-ink-3';

    return (
        <SettingsLayout wide title={t('ad.settings.i.workflow')}>
            <CatalogNav />
            <FormAlert message={error} />
            {rows === null ? (error ? null : <Skeleton className="h-64 w-full" />) : (
                <Card className="overflow-hidden" data-testid="workflow-table">
                    <table className="hidden w-full text-[13px] lg:table">
                        <caption className="sr-only">{t('ad.settings.i.workflow')}</caption>
                        <thead>
                            <tr>
                                <th scope="col" className={`${th} ps-6 text-start`}>{t('ad.f.department')}</th>
                                {FLAGS.map((f) => <th key={f.key} scope="col" className={`${th} text-center`}>{t(f.label)}</th>)}
                                <th scope="col" className={`${th} text-center`}>{t('rng.wf.critical')}</th>
                                <th scope="col" className={`${th} text-center`}>{t('ad.wf.auto')}</th>
                                <th scope="col" className={`${th} pe-6`}><span className="sr-only">{t('rng.wf.edit')}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((r) => (
                                <tr key={r.department_id} className="group [&:not(:last-child)>*]:border-b [&>*]:border-line">
                                    <th scope="row" className="h-12 ps-6 pe-3 text-start font-medium text-ink">{r.name}</th>
                                    {FLAGS.map((f) => <td key={f.key} className="px-3 text-center align-middle">{toggle(r, f)}</td>)}
                                    <td className="px-3 text-center text-ink-3">{t('rng.wf.always')}</td>
                                    <td className="px-3 text-center">{auto(r)}</td>
                                    <td className="pe-4 text-end"><RowActions actions={actions(r)} label={`${t('rng.wf.edit')}: ${r.name}`} /></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <ul className="divide-y divide-line lg:hidden">
                        {rows.map((r) => (
                            <li key={r.department_id} className="px-4 py-3">
                                <div className="flex items-center justify-between gap-2"><h2 className="text-[14px] font-semibold text-ink">{r.name}</h2><RowActions actions={actions(r)} label={`${t('rng.wf.edit')}: ${r.name}`} /></div>
                                <div className="mt-1 grid grid-cols-1 gap-x-8 gap-y-2 sm:grid-cols-2">
                                    {FLAGS.map((f) => <div key={f.key} className="flex items-center justify-between gap-3 text-[13px] text-ink-2">{t(f.label)}{toggle(r, f)}</div>)}
                                    <div className="flex items-center justify-between gap-3 text-[13px] text-ink-2">{t('rng.wf.critical')}<span className="text-ink-3">{t('rng.wf.always')}</span></div>
                                    <div className="flex items-center justify-between gap-3 text-[13px] text-ink-2">{t('ad.wf.auto')}{auto(r)}</div>
                                </div>
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            {editing ? <WorkflowSheet key={editing.department_id} row={editing} perms={perms} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); void load(); }} /> : null}
        </SettingsLayout>
    );
}

/** Who enters, verifies and approves (chosen from the permissions, never typed), and automatic approval with its conditions. */
function WorkflowSheet({ row, perms, onClose, onSaved }: { row: Wf; perms: string[]; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [d, setD] = useState(row);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const set = <K extends keyof Wf>(k: K, v: Wf[K]) => setD((x) => ({ ...x, [k]: v }));
    const rules = d.auto_verify_rules ?? {};
    const rule = (k: keyof Rules, v: boolean) => set('auto_verify_rules', { ...rules, [k]: v });
    // imaging permissions may be stored for a department: keep showing the stored one
    const opts = (stored: string) => [...new Set([...perms.filter((p) => ['results.enter', 'results.verify', 'results.approve'].includes(p)), stored])]
        .map((p) => ({ value: p, label: p.startsWith('results.') ? t(`ad.wf.perm.${p.split('.')[1]}` as MessageKey) : p }));
    const save = async () => {
        setBusy(true);
        setErrors({});
        try {
            await put(d);
            toast.success(t('ad.saved'));
            onSaved();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(e.firstErrors);
            else toast.error(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Sheet open onClose={onClose} title={row.name} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={() => void save()} data-testid="workflow-save">{t('common.save')}</Button></>}>
            <div className="flex flex-col gap-4">
                <Select label={t('ad.wf.enter')} value={d.enter_permission} onChange={(e) => set('enter_permission', e.target.value)} options={opts(row.enter_permission)} error={errors.enter_permission} />
                <Select label={t('ad.wf.verify')} value={d.verify_permission} onChange={(e) => set('verify_permission', e.target.value)} options={opts(row.verify_permission)} error={errors.verify_permission} />
                <Select label={t('ad.wf.approve')} value={d.approve_permission} onChange={(e) => set('approve_permission', e.target.value)} options={opts(row.approve_permission)} error={errors.approve_permission} />
                <div className="border-t border-line pt-3">
                    <ToggleRow label={t('ad.wf.auto')} hint={t('ad.wf.autoHint')} checked={d.auto_verify_enabled} onChange={(v) => set('auto_verify_enabled', v)} />
                    {errors.auto_verify_enabled ? <p role="alert" className="text-xs text-danger">{errors.auto_verify_enabled}</p> : null}
                    {d.auto_verify_enabled ? (
                        <div className="ms-3 border-s border-line ps-3">
                            <ToggleRow label={t('ad.wf.autoNormal')} checked={rules.normal_only ?? true} onChange={(v) => rule('normal_only', v)} />
                            <ToggleRow label={t('ad.wf.autoAnalyzer')} checked={rules.analyzer_only ?? true} onChange={(v) => rule('analyzer_only', v)} />
                            <ToggleRow label={t('ad.wf.autoDelta')} checked={rules.no_delta_flag ?? true} onChange={(v) => rule('no_delta_flag', v)} />
                        </div>
                    ) : null}
                </div>
            </div>
        </Sheet>
    );
}
