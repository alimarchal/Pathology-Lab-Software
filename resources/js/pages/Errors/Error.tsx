import { usePage } from '@inertiajs/react';
import { ErrorView } from '@/components/shell/ErrorView';
import AppLayout from '@/layouts/AppLayout';
import type { SharedProps } from '@/types/shared';

interface Props {
    status: number;
    message?: string;
}

const TITLES: Record<number, string> = { 403: 'Forbidden', 404: 'Not found', 419: 'Session expired', 500: 'Server error', 503: 'Maintenance' };

/**
 * Error page in the app style (403 / 404 / 419 / 500 / 503). Render it from the server with
 * `Inertia::render('Errors/Error', ['status' => $code])->toResponse($request)->setStatusCode($code)` (see docs/ui/foundation.md),
 * or navigate to it via the client-side httpException hook in AppProviders. Signed-out visitors get the bare view.
 */
export default function ErrorPage({ status, message }: Props) {
    const auth = usePage<SharedProps>().props.auth;
    const view = <ErrorView status={status} message={message} homeHref={usePage<SharedProps>().props.nav?.landing.href ?? '/'} />;
    return auth ? (
        <AppLayout title={TITLES[status] ?? 'Error'}>{view}</AppLayout>
    ) : (
        <div className="grid min-h-screen place-items-center">{view}</div>
    );
}
