import { useEffect, useState, type ReactElement } from 'react';
import { router } from '@inertiajs/react';
import { Sheet, Button, ToastProvider } from '@/components/ui';
import { ConfirmProvider } from '@/components/form/ConfirmDialog';
import { ErrorBoundary } from '@/components/shell/ErrorBoundary';
import { ErrorView } from '@/components/shell/ErrorView';
import { clearSessionExpired, markSessionExpired, useSessionExpired } from '@/lib/session';
import { useI18n } from '@/lib/i18n';

interface Overlay {
    status: number;
}

/**
 * App-level plumbing that needs no page props:
 * - Inertia `httpException` (a non-Inertia error response): 419 raises the session-expired dialog; 403/404/5xx render the error view
 *   instead of Inertia's raw HTML modal.
 * - Session-expired dialog (raised by lib/http.ts on 401/419 as well).
 */
function AppEffects() {
    const { t } = useI18n();
    const expired = useSessionExpired();
    const [overlay, setOverlay] = useState<Overlay | null>(null);

    useEffect(() => {
        const offHttp = router.on('httpException', (event) => {
            const status = event.detail.response.status;
            if (status === 419) {
                markSessionExpired();
                event.preventDefault();
            } else if (status === 403 || status === 404 || status >= 500) {
                setOverlay({ status });
                event.preventDefault();
            }
        });
        const offNav = router.on('navigate', () => setOverlay(null));
        return () => {
            offHttp();
            offNav();
        };
    }, []);

    return (
        <>
            {overlay ? (
                <div className="fixed inset-0 z-[60] overflow-auto bg-bg">
                    <ErrorView status={overlay.status} />
                </div>
            ) : null}
            <Sheet
                open={expired}
                onClose={clearSessionExpired}
                placement="center"
                title={t('session.expired.title')}
                description={t('session.expired.body')}
                footer={
                    <>
                        <Button onClick={clearSessionExpired}>{t('session.expired.stay')}</Button>
                        <Button variant="primary" data-autofocus onClick={() => window.location.assign('/login')}>
                            {t('session.expired.signin')}
                        </Button>
                    </>
                }
            >
                <p className="text-sm text-ink-2">{t('session.expired.hint')}</p>
            </Sheet>
        </>
    );
}

/** Pass as `withApp` to createInertiaApp. */
export function withProviders(app: ReactElement): ReactElement {
    return (
        <ErrorBoundary>
            <ToastProvider>
                <ConfirmProvider>
                    <AppEffects />
                    {app}
                </ConfirmProvider>
            </ToastProvider>
        </ErrorBoundary>
    );
}
