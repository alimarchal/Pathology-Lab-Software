import { useState, type FormEvent } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Copy, ShieldCheck, ShieldOff } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Input } from '@/components/ui';
import { Section } from '@/components/admin/kit';
import { useFlash } from '@/components/shell/FlashBridge';
import { useI18n } from '@/lib/i18n';

interface Props { enabled: boolean; pending: boolean }

export default function TwoFactor({ enabled, pending }: Props) {
    const { t } = useI18n();
    const flash = useFlash();
    const setup = flash.two_factor ?? null;
    const codes = flash.recovery_codes ?? null;
    const confirm = useForm({ code: '' });
    const disable = useForm({ password: '' });
    const [busy, setBusy] = useState(false);
    const [copied, setCopied] = useState(false);

    const begin = () => router.post('/account/two-factor', {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const submitConfirm = (e: FormEvent) => { e.preventDefault(); confirm.post('/account/two-factor/confirm', { preserveScroll: true, onSuccess: () => confirm.reset() }); };
    const submitDisable = (e: FormEvent) => { e.preventDefault(); disable.delete('/account/two-factor', { preserveScroll: true, onSuccess: () => disable.reset() }); };
    const copyCodes = async () => { try { await navigator.clipboard.writeText((codes ?? []).join('\n')); setCopied(true); } catch { /* selectable anyway */ } };

    return (
        <AppLayout title={t('ad.settings.i.two_factor')}>
            <div className="mx-auto flex max-w-2xl flex-col gap-5">
                <Section title={t('ad.settings.i.two_factor')} hint={t('ad.tf.hint')} action={<Badge tone={enabled ? 'success' : 'neutral'}>{enabled ? <ShieldCheck className="me-1 size-3.5" aria-hidden /> : <ShieldOff className="me-1 size-3.5" aria-hidden />}{enabled ? t('ad.on') : t('ad.off')}</Badge>}>
                    {codes ? (
                        <div role="status" data-testid="recovery-codes">
                            <p className="mb-2 text-sm font-medium text-ink">{t('ad.tf.codesTitle')}</p>
                            <p className="mb-3 text-[13px] text-ink-3">{t('ad.tf.codesBody')}</p>
                            <ul className="grid grid-cols-2 gap-2 rounded-xl bg-active p-3 font-mono text-[15px] text-ink select-all">{codes.map((c) => <li key={c}>{c}</li>)}</ul>
                            <Button className="mt-3" size="sm" icon={<Copy className="size-4" aria-hidden />} onClick={() => void copyCodes()}>{copied ? t('ad.secret.copied') : t('ad.secret.copy')}</Button>
                        </div>
                    ) : enabled ? (
                        <form onSubmit={submitDisable} className="flex max-w-sm flex-col gap-3" noValidate>
                            <p className="text-sm text-ink-2">{t('ad.tf.enabledBody')}</p>
                            <Input label={t('ad.pw.current')} type="password" autoComplete="current-password" value={disable.data.password} onChange={(e) => disable.setData('password', e.target.value)} error={disable.errors.password} required />
                            <div><Button type="submit" variant="danger" loading={disable.processing}>{t('ad.tf.disable')}</Button></div>
                        </form>
                    ) : setup || pending ? (
                        <div className="flex flex-col gap-4">
                            {setup ? (
                                <div className="flex flex-wrap items-start gap-5">
                                    {setup.qr ? <img src={setup.qr} alt={t('ad.tf.qrAlt')} width={176} height={176} className="size-44 rounded-xl bg-white p-2" /> : null}
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm text-ink-2">{t('ad.tf.scan')}</p>
                                        <p className="mt-2 text-[13px] text-ink-3">{t('ad.tf.manual')}</p>
                                        <code className="mt-1 block rounded-lg bg-active px-3 py-2 text-[15px] font-semibold tracking-wider break-all select-all text-ink" data-testid="tf-secret">{setup.secret}</code>
                                    </div>
                                </div>
                            ) : <p className="text-sm text-ink-2">{t('ad.tf.pending')}</p>}
                            <form onSubmit={submitConfirm} className="flex max-w-sm flex-col gap-3" noValidate>
                                <Input label={t('ad.tf.code')} inputMode="numeric" autoComplete="one-time-code" maxLength={12} value={confirm.data.code} onChange={(e) => confirm.setData('code', e.target.value)} error={confirm.errors.code} required data-testid="tf-code" />
                                <div className="flex gap-2"><Button type="submit" variant="primary" loading={confirm.processing}>{t('ad.tf.confirm')}</Button>{!setup ? <Button loading={busy} onClick={begin} data-testid="tf-restart">{t('ad.tf.restart')}</Button> : null}</div>
                            </form>
                        </div>
                    ) : (
                        <div className="flex flex-col items-start gap-3"><p className="text-sm text-ink-2">{t('ad.tf.offBody')}</p><Button variant="primary" loading={busy} onClick={begin} data-testid="tf-begin">{t('ad.tf.begin')}</Button></div>
                    )}
                </Section>
            </div>
        </AppLayout>
    );
}
