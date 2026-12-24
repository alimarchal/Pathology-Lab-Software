import { usePage } from '@inertiajs/react';
import { RefreshCw } from 'lucide-react';
import { ErrorView } from '@/components/shell/ErrorView';
import { Button, LinkButton } from '@/components/ui';
import AppLayout from '@/layouts/AppLayout';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

interface Props { status: number; message?: string; bare?: boolean }

const KNOWN = [403, 404, 419, 500, 503];

/**
 * Error page in the app style (403 / 404 / 419 / 500 / 503). Render it from the server with
 * App\Support\Http\ErrorPage (page opened directly),
 * or navigate to it via the client-side httpException hook in AppProviders. Signed-out visitors get the bare view.
 */
export default function ErrorPage({ status, message, bare }: Props) {
    const { t } = useI18n();
    const { auth, nav } = usePage<SharedProps>().props;
    const home = nav?.landing.href ?? '/';
    if (!auth || !nav || bare) return <div className="grid min-h-screen place-items-center"><ErrorView status={status} message={message} homeHref={home} /></div>;
    const code = KNOWN.includes(status) ? status : 500;
    return (
        <AppLayout title={t(`error.${code}.title` as MessageKey)} subtitle={String(status)}>
            <div role="alert" className="flex max-w-xl flex-col gap-5">
                <p className="text-[15px] text-ink-2">{message ?? t(`error.${code}.body` as MessageKey)}</p>
                <div className="flex flex-wrap gap-2">
                    {status === 419 || status >= 500 ? <Button variant="primary" icon={<RefreshCw className="size-4" aria-hidden />} onClick={() => window.location.reload()}>{t('error.reload')}</Button> : null}
                    <Button onClick={() => window.history.back()}>{t('error.back')}</Button>
                    <LinkButton href={home}>{t('error.home')}</LinkButton>
                </div>
            </div>
        </AppLayout>
    );
}
