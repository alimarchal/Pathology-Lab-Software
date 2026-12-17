import type { ReactNode } from 'react';
import { ArrowLeft, Clock3, FileQuestion, Home, RefreshCw, ServerCrash, ShieldOff, Wrench } from 'lucide-react';
import { Button } from '@/components/ui';
import { useI18n, type MessageKey } from '@/lib/i18n';

const META: Record<number, { icon: typeof ShieldOff; title: MessageKey; body: MessageKey }> = {
    403: { icon: ShieldOff, title: 'error.403.title', body: 'error.403.body' },
    404: { icon: FileQuestion, title: 'error.404.title', body: 'error.404.body' },
    419: { icon: Clock3, title: 'error.419.title', body: 'error.419.body' },
    500: { icon: ServerCrash, title: 'error.500.title', body: 'error.500.body' },
    503: { icon: Wrench, title: 'error.503.title', body: 'error.503.body' },
};

interface Props {
    status: number;
    message?: string;
    homeHref?: string;
    /** Extra content under the buttons (e.g. a request id). */
    children?: ReactNode;
}

/** Full-width error state used by the Errors/Error page, the 500 error boundary and the Inertia httpException overlay. */
export function ErrorView({ status, message, homeHref = '/', children }: Props) {
    const { t } = useI18n();
    const meta = META[status] ?? META[500]!;
    const Icon = meta.icon;
    return (
        <div role="alert" className="mx-auto flex max-w-md flex-col items-center gap-5 px-6 py-20 text-center">
            <div className="grid size-16 place-items-center rounded-2xl bg-active text-ink-3">
                <Icon className="size-7" strokeWidth={1.5} aria-hidden />
            </div>
            <div>
                <p className="text-[13px] font-semibold tracking-wide text-ink-3 tabular-nums">{status}</p>
                <h1 className="mt-1 text-2xl font-semibold tracking-tight text-ink">{t(meta.title)}</h1>
                <p className="mt-2 text-[15px] text-ink-2">{message ?? t(meta.body)}</p>
            </div>
            <div className="flex flex-wrap justify-center gap-2">
                {status === 419 || status >= 500 ? (
                    <Button variant="primary" icon={<RefreshCw className="size-4" aria-hidden />} onClick={() => window.location.reload()}>
                        {t('error.reload')}
                    </Button>
                ) : null}
                <Button icon={<ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />} onClick={() => window.history.back()}>
                    {t('error.back')}
                </Button>
                <a
                    href={homeHref}
                    className="inline-flex h-9 items-center justify-center gap-2 rounded-[10px] bg-surface px-4 text-sm font-medium text-ink shadow-sm transition hover:bg-hover"
                >
                    <Home className="size-4" aria-hidden />
                    {t('error.home')}
                </a>
            </div>
            {children}
        </div>
    );
}
