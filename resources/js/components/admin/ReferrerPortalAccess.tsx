import { useCallback, useEffect, useState } from 'react';
import { Copy, KeyRound, ShieldOff, UserCheck } from 'lucide-react';
import { Badge, Button, useToast } from '@/components/ui';
import { A, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { usePermission } from '@/lib/permissions';

interface State {
    eligible: boolean; has_account: boolean; is_active: boolean | null; login: string | null; must_change_password: boolean | null; temp_password_expires_at: string | null;
    temp_password_expired: boolean | null; notify_email: boolean | null; session_active: boolean; locked_until: string | null; last_login_at: string | null; has_email: boolean;
}
interface Shown { login: string; password: string }

/** Doctor-portal login of one referrer: issue (the temporary password is shown ONCE), reset, switch off / on, release a session, lift a lockout. */
export function ReferrerPortalAccess({ referrerId }: { referrerId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const [state, setState] = useState<State | null>(null);
    const [shown, setShown] = useState<Shown | null>(null);
    const [busy, setBusy] = useState(false);
    const base = `${A}/referrers/${referrerId}/portal`;

    const allowed = can('referrers.portal_manage');
    const load = useCallback(() => api.get<Envelope<State>>(base).then((r) => setState(r.data)).catch(() => toast.error(t('common.error'))), [base, t, toast]);
    useEffect(() => { if (allowed) void load(); }, [allowed, load]);

    if (!allowed) return null;

    const act = async (method: 'post' | 'patch', path: string, body?: unknown, withSecret = false) => {
        setBusy(true);
        try {
            const res = method === 'post' ? await api.post<Envelope<State> & { temp_password?: string; username?: string }>(base + path, body) : await api.patch<Envelope<State>>(base + path, body);
            setState(res.data);
            if (withSecret) {
                const r = res as { temp_password?: string; username?: string };
                if (r.temp_password) setShown({ login: r.username ?? state?.login ?? '', password: r.temp_password });
            }
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    const copy = (text: string) => void navigator.clipboard?.writeText(text).then(() => toast.success(t('dp.staff.copied')));

    return (
        <section aria-labelledby="doc-portal-h" className="mt-4 rounded-xl bg-surface-2 p-4" data-testid="doctor-portal-access">
            <div className="flex flex-wrap items-center gap-2">
                <h3 id="doc-portal-h" className="text-[15px] font-semibold text-ink">{t('dp.staff.title')}</h3>
                {state?.has_account ? <Badge tone={state.is_active ? 'success' : 'neutral'}>{state.is_active ? t('dp.staff.active') : t('dp.staff.off')}</Badge> : null}
                {state?.locked_until ? <Badge tone="danger">{t('dp.staff.locked')}</Badge> : null}
                {state?.session_active ? <Badge tone="accent">{t('dp.staff.inUse')}</Badge> : null}
            </div>
            <p className="mt-1 text-[13px] text-ink-3">{t('dp.staff.hint')}</p>

            {state === null ? null : !state.eligible && !state.has_account ? <p className="mt-3 text-[13px] text-ink-2">{t('dp.staff.notEligible')}</p> : (
                <div className="mt-3 flex flex-col gap-3">
                    {state.has_account ? (
                        <dl className="grid gap-x-6 gap-y-1 text-[13px] sm:grid-cols-2">
                            <div><dt className="inline text-ink-3">{t('dp.staff.login')}: </dt><dd className="ltr-iso inline font-medium text-ink" data-testid="doctor-login-code">{state.login}</dd></div>
                            <div><dt className="inline text-ink-3">{t('dp.staff.lastLogin')}: </dt><dd className="inline text-ink">{state.last_login_at ? formatDate(state.last_login_at, true) : t('dp.staff.never')}</dd></div>
                            {state.must_change_password ? <div className="sm:col-span-2 text-warning">{state.temp_password_expired ? t('dp.staff.tempExpired') : t('dp.staff.tempPending', { date: formatDate(state.temp_password_expires_at) })}</div> : null}
                        </dl>
                    ) : null}

                    <div className="flex flex-wrap gap-2">
                        {!state.has_account ? <Button variant="primary" loading={busy} icon={<UserCheck className="size-4" aria-hidden />} onClick={() => void act('post', '', {}, true)} data-testid="doctor-issue">{t('dp.staff.issue')}</Button> : null}
                        {state.has_account && state.is_active ? <Button variant="secondary" loading={busy} icon={<KeyRound className="size-4" aria-hidden />} onClick={() => void act('post', '/reset', {}, true)} data-testid="doctor-reset">{t('dp.staff.reset')}</Button> : null}
                        {state.has_account && state.session_active ? <Button variant="secondary" loading={busy} onClick={() => void act('post', '/release-session', {})}>{t('dp.staff.release')}</Button> : null}
                        {state.has_account && state.locked_until ? <Button variant="secondary" loading={busy} onClick={() => void act('post', '/unlock', {})}>{t('dp.staff.unlock')}</Button> : null}
                        {state.has_account ? <Button variant="ghost" loading={busy} icon={state.is_active ? <ShieldOff className="size-4" aria-hidden /> : undefined} onClick={() => void act('patch', '', { active: !state.is_active })} data-testid="doctor-toggle">{state.is_active ? t('dp.staff.switchOff') : t('dp.staff.switchOn')}</Button> : null}
                    </div>

                    {shown ? (
                        <div role="alert" className="rounded-xl border border-warning/40 bg-warning-soft p-3 text-[13px]" data-testid="doctor-secret">
                            <p className="font-semibold text-ink">{t('dp.staff.once')}</p>
                            <p className="mt-1 text-ink-2">{t('dp.staff.onceHint')}</p>
                            <div className="mt-2 grid gap-1 font-mono text-[14px]" dir="ltr">
                                <span>{t('dp.staff.login')}: <b data-testid="doctor-secret-login">{shown.login}</b></span>
                                <span>{t('dp.staff.password')}: <b data-testid="doctor-secret-password">{shown.password}</b></span>
                                <span>{window.location.origin}/doctor/login</span>
                            </div>
                            <div className="mt-2 flex gap-2">
                                <Button size="sm" variant="secondary" icon={<Copy className="size-4" aria-hidden />} onClick={() => copy(`${window.location.origin}/doctor/login\n${shown.login}\n${shown.password}`)}>{t('dp.staff.copy')}</Button>
                                <Button size="sm" variant="ghost" onClick={() => setShown(null)}>{t('dp.staff.hide')}</Button>
                            </div>
                        </div>
                    ) : null}
                </div>
            )}
        </section>
    );
}
