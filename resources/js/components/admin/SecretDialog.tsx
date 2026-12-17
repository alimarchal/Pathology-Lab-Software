import { useState } from 'react';
import { Check, Copy } from 'lucide-react';
import { Button, Sheet } from '@/components/ui';
import { useI18n } from '@/lib/i18n';

/** Shows a one-time secret (temporary password, API secret). It is never stored client-side; closing it discards it. */
export function SecretDialog({ title, description, secret, onClose }: { title: string; description: string; secret: string; onClose: () => void }) {
    const { t } = useI18n();
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        try { await navigator.clipboard.writeText(secret); setCopied(true); } catch { /* clipboard blocked: the value is selectable */ }
    };
    return (
        <Sheet open onClose={onClose} title={title} description={description} placement="center" footer={<Button variant="primary" onClick={onClose}>{t('ad.secret.done')}</Button>}>
            <div className="flex items-center gap-2 rounded-xl bg-active p-3">
                <code className="min-w-0 flex-1 text-[18px] font-semibold tracking-wide break-all select-all text-ink" data-testid="one-time-secret">{secret}</code>
                <Button size="sm" icon={copied ? <Check className="size-4" aria-hidden /> : <Copy className="size-4" aria-hidden />} onClick={() => void copy()}>{copied ? t('ad.secret.copied') : t('ad.secret.copy')}</Button>
            </div>
            <p className="mt-3 text-[13px] text-ink-3">{t('ad.secret.once')}</p>
        </Sheet>
    );
}
