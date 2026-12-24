import { useEffect, useState } from 'react';
import { KeyRound } from 'lucide-react';
import { Badge, Button, Sheet, Skeleton, Switch, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

interface State { has_account: boolean; is_active: boolean | null; locked_until: string | null; session_active: boolean }
interface Answer { data: State; login?: string; temp_password?: string }

/** The patient's own online login, for the desk: make one, give a new password when the old one is forgotten, unlock it, switch it off. */
export function PortalLoginSheet({ patientId, name, onClose }: { patientId: string; name: string; onClose: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const base = `/patients/${patientId}/portal`;
    const [state, setState] = useState<State | null>(null);
    const [given, setGiven] = useState<{ login: string; password: string } | null>(null);
    const [busy, setBusy] = useState(false);
    useEffect(() => { api.get<Answer>(base).then((r) => setState(r.data)).catch(() => toast.error(t('common.error'))); }, [base]);

    const run = async (call: () => Promise<Answer>) => {
        setBusy(true);
        try {
            const r = await call();
            setState(r.data);
            if (r.temp_password) setGiven({ login: r.login ?? '', password: r.temp_password });
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    const main = state?.has_account ? <Button variant="primary" loading={busy} icon={<KeyRound className="size-4" aria-hidden />} onClick={() => void run(() => api.post(`${base}/reset`))} data-testid="portal-reset">{t('pl.newPassword')}</Button>
        : <Button variant="primary" loading={busy} disabled={!state} icon={<KeyRound className="size-4" aria-hidden />} onClick={() => void run(() => api.post(base))} data-testid="portal-create">{t('pl.create')}</Button>;

    return (
        <Sheet open onClose={onClose} title={t('pl.title')} description={name} footer={given ? <Button variant="primary" onClick={onClose}>{t('common.close')}</Button> : <><Button onClick={onClose}>{t('common.cancel')}</Button>{main}</>}>
            {state === null ? <Skeleton className="h-16 w-full" /> : given ? (
                <div className="flex flex-col gap-3" data-testid="portal-given">
                    <p className="text-[14px] text-ink-2">{t('pl.tell')}</p>
                    <dl className="grid grid-cols-2 gap-3 rounded-xl bg-surface-2 p-4 ring-1 ring-line">
                        <div><dt className="text-[12.5px] text-ink-3">{t('pl.login')}</dt><dd className="ltr-iso mt-0.5 text-[18px] font-semibold text-ink">{given.login}</dd></div>
                        <div><dt className="text-[12.5px] text-ink-3">{t('pl.password')}</dt><dd className="ltr-iso mt-0.5 text-[18px] font-semibold tracking-wider text-ink">{given.password}</dd></div>
                    </dl>
                </div>
            ) : state.has_account ? (
                <div className="flex flex-col gap-3">
                    <p className="text-[14px] text-ink-2">{t('pl.hint')}</p>
                    {state.locked_until ? <p className="flex items-center gap-2 text-[14px]"><Badge tone="warning">{t('pl.locked')}</Badge><Button size="sm" disabled={busy} onClick={() => void run(() => api.post(`${base}/unlock`))}>{t('pl.unlock')}</Button></p> : null}
                    <div className="flex items-center justify-between gap-3 border-t border-line pt-3"><span className="text-[14px] text-ink">{t('pl.active')}</span><Switch label={t('pl.active')} checked={state.is_active === true} disabled={busy} onChange={(v) => void run(() => api.patch(base, { active: v }))} /></div>
                </div>
            ) : <p className="text-[14px] text-ink-2">{t('pl.none')}</p>}
        </Sheet>
    );
}
