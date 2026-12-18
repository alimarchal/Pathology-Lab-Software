import { useEffect, useState } from 'react';
import { Button, Checkbox, Input, Sheet, Switch, Textarea } from '@/components/ui';
import { api, HttpError, firstErrors } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

export interface CompanyRow {
    id: string;
    name: string;
    slug: string;
    is_active: boolean;
    max_users: number | null;
    max_branches: number | null;
    enabled_modules: string[] | null;
    users_count: number;
    branches_count: number;
    created_at: string;
    suspended_at: string | null;
    suspension_reason: string | null;
}

/** Plan and caps of one company: modules (all or a chosen set), user and branch caps. PUT /platform/companies/{id}/plan (audited). */
export function PlanSheet({ company, modules, onClose, onSaved }: { company: CompanyRow | null; modules: string[]; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const [users, setUsers] = useState('');
    const [branches, setBranches] = useState('');
    const [all, setAll] = useState(true);
    const [chosen, setChosen] = useState<string[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [formError, setFormError] = useState<string | null>(null);

    useEffect(() => {
        if (!company) return;
        setUsers(company.max_users === null ? '' : String(company.max_users));
        setBranches(company.max_branches === null ? '' : String(company.max_branches));
        setAll(company.enabled_modules === null);
        setChosen(company.enabled_modules ?? modules);
        setErrors({});
        setFormError(null);
    }, [company, modules]);

    const save = async (): Promise<void> => {
        if (!company) return;
        setBusy(true);
        setErrors({});
        setFormError(null);
        try {
            await api.put(`/platform/companies/${company.id}/plan`, {
                max_users: users.trim() === '' ? null : Number(users),
                max_branches: branches.trim() === '' ? null : Number(branches),
                enabled_modules: all ? null : chosen,
            });
            onSaved();
            onClose();
        } catch (e) {
            if (e instanceof HttpError && e.status === 422) setErrors(firstErrors(e.errors));
            else setFormError(e instanceof Error ? e.message : 'Error');
        } finally {
            setBusy(false);
        }
    };

    const toggle = (m: string, on: boolean): void => setChosen((c) => (on ? [...new Set([...c, m])] : c.filter((x) => x !== m)));

    return (
        <Sheet
            open={company !== null}
            onClose={onClose}
            title={t('pt.plan.title', { name: company?.name ?? '' })}
            description={t('pt.plan.intro')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant="primary" loading={busy} onClick={() => void save()} data-testid="plan-save">{t('common.save')}</Button>
                </>
            }
        >
            <div className="flex flex-col gap-4">
                {formError ? <p role="alert" className="rounded-xl bg-danger-soft px-3 py-2 text-[13px] text-danger">{formError}</p> : null}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <Input label={t('pt.plan.maxUsers')} type="number" inputMode="numeric" min={1} value={users} onChange={(e) => setUsers(e.target.value)} error={errors.max_users} hint={t('pt.plan.capHint', { used: company?.users_count ?? 0 })} data-testid="plan-max-users" />
                    <Input label={t('pt.plan.maxBranches')} type="number" inputMode="numeric" min={1} value={branches} onChange={(e) => setBranches(e.target.value)} error={errors.max_branches} hint={t('pt.plan.capHint', { used: company?.branches_count ?? 0 })} data-testid="plan-max-branches" />
                </div>
                <div className="flex items-center justify-between gap-3 rounded-xl bg-active px-3 py-2.5">
                    <span className="text-[14px] font-medium text-ink">{t('pt.plan.allModules')}</span>
                    <Switch checked={all} onChange={setAll} label={t('pt.plan.allModules')} data-testid="plan-all-modules" />
                </div>
                {!all ? (
                    <fieldset className="flex flex-col gap-2">
                        <legend className="mb-1 text-[13px] font-medium text-ink-2">{t('pt.plan.modules')}</legend>
                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            {modules.map((m) => (
                                <Checkbox key={m} label={t(`pt.module.${m}` as MessageKey)} checked={chosen.includes(m)} onChange={(e) => toggle(m, e.target.checked)} data-testid={`plan-module-${m}`} />
                            ))}
                        </div>
                        {errors.enabled_modules ? <p role="alert" className="text-xs text-danger">{errors.enabled_modules}</p> : null}
                        <p className="text-[12px] text-ink-3">{t('pt.plan.coreHint')}</p>
                    </fieldset>
                ) : null}
            </div>
        </Sheet>
    );
}

/** Suspend (reason required) or reactivate one company. Data is never touched. */
export function SuspendSheet({ company, onClose, onDone }: { company: CompanyRow | null; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const suspended = company ? !company.is_active : false;

    useEffect(() => {
        setReason('');
        setError(null);
    }, [company]);

    const run = async (): Promise<void> => {
        if (!company) return;
        setBusy(true);
        setError(null);
        try {
            if (suspended) await api.post(`/platform/companies/${company.id}/reactivate`, {});
            else await api.post(`/platform/companies/${company.id}/suspend`, { reason });
            onDone();
            onClose();
        } catch (e) {
            setError(e instanceof HttpError ? (e.firstErrors.reason ?? e.firstErrors.company ?? e.message) : t('common.loadError'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Sheet
            open={company !== null}
            onClose={onClose}
            placement="center"
            title={suspended ? t('pt.react.title', { name: company?.name ?? '' }) : t('pt.suspend.title', { name: company?.name ?? '' })}
            description={suspended ? t('pt.react.intro') : t('pt.suspend.intro')}
            footer={
                <>
                    <Button onClick={onClose}>{t('common.cancel')}</Button>
                    <Button variant={suspended ? 'primary' : 'danger'} loading={busy} disabled={!suspended && reason.trim().length < 3} onClick={() => void run()} data-testid="suspend-confirm">
                        {suspended ? t('pt.react.action') : t('pt.suspend.action')}
                    </Button>
                </>
            }
        >
            {suspended ? (
                company?.suspension_reason ? <p className="text-[14px] text-ink-2">{t('pt.suspend.reasonWas')}: <bdi className="font-medium text-ink">{company.suspension_reason}</bdi></p> : null
            ) : (
                <Textarea label={t('pt.suspend.reason')} value={reason} onChange={(e) => setReason(e.target.value)} rows={3} maxLength={255} required data-testid="suspend-reason" />
            )}
            {error ? <p role="alert" className="mt-3 rounded-xl bg-danger-soft px-3 py-2 text-[13px] text-danger">{error}</p> : null}
        </Sheet>
    );
}
