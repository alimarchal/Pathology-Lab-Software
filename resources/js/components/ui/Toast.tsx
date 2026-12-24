import { createContext, useCallback, useContext, useMemo, useRef, useState, type ReactNode } from 'react';
import { AlertCircle, AlertTriangle, CheckCircle2, Info, Loader2, X } from 'lucide-react';
import { useI18n } from '@/lib/i18n';

export type ToastTone = 'success' | 'error' | 'info' | 'warning' | 'loading';

interface ToastItem {
    id: number;
    tone: ToastTone;
    message: string;
    action?: { label: string; onClick: () => void };
}

export interface ToastOptions {
    action?: { label: string; onClick: () => void };
    /** ms; 0 = stays until dismissed. Default 4000 (errors 7000). */
    duration?: number;
}

export interface ToastApi {
    show: (message: string, tone?: ToastTone, options?: ToastOptions) => number;
    success: (message: string, options?: ToastOptions) => number;
    error: (message: string, options?: ToastOptions) => number;
    info: (message: string, options?: ToastOptions) => number;
    warning: (message: string, options?: ToastOptions) => number;
    dismiss: (id: number) => void;
    /**
     * Optimistic toast: shows `loading` immediately, then flips to success/error when the promise settles.
     * Resolves/rejects exactly like the original promise.
     */
    promise: <T>(promise: Promise<T>, messages: { loading: string; success: string | ((value: T) => string); error?: string | ((err: unknown) => string) }) => Promise<T>;
}

const ToastContext = createContext<ToastApi | null>(null);

const icons: Record<ToastTone, ReactNode> = {
    success: <CheckCircle2 className="size-[18px] shrink-0 text-success" aria-hidden />,
    error: <AlertCircle className="size-[18px] shrink-0 text-danger" aria-hidden />,
    info: <Info className="size-[18px] shrink-0 text-accent" aria-hidden />,
    warning: <AlertTriangle className="size-[18px] shrink-0 text-warning" aria-hidden />,
    loading: <Loader2 className="size-[18px] shrink-0 animate-spin text-ink-3" aria-hidden />,
};

export function ToastProvider({ children }: { children: ReactNode }) {
    const { t } = useI18n();
    const [items, setItems] = useState<ToastItem[]>([]);
    const seq = useRef(0);
    const timers = useRef(new Map<number, number>());

    const dismiss = useCallback((id: number) => {
        window.clearTimeout(timers.current.get(id));
        timers.current.delete(id);
        setItems((prev) => prev.filter((x) => x.id !== id));
    }, []);

    const schedule = useCallback(
        (id: number, tone: ToastTone, duration?: number) => {
            window.clearTimeout(timers.current.get(id));
            const ms = duration ?? (tone === 'error' ? 7000 : 4000);
            if (ms > 0 && tone !== 'loading') timers.current.set(id, window.setTimeout(() => dismiss(id), ms));
        },
        [dismiss],
    );

    const show = useCallback(
        (message: string, tone: ToastTone = 'info', options?: ToastOptions) => {
            const id = ++seq.current;
            setItems((prev) => [...prev.slice(-3), { id, tone, message, action: options?.action }]);
            schedule(id, tone, options?.duration);
            return id;
        },
        [schedule],
    );

    const api = useMemo<ToastApi>(
        () => ({
            show,
            success: (m, o) => show(m, 'success', o),
            error: (m, o) => show(m, 'error', o),
            info: (m, o) => show(m, 'info', o),
            warning: (m, o) => show(m, 'warning', o),
            dismiss,
            promise: async (promise, messages) => {
                const id = show(messages.loading, 'loading');
                const update = (tone: ToastTone, message: string) => {
                    setItems((prev) => prev.map((x) => (x.id === id ? { ...x, tone, message } : x)));
                    schedule(id, tone);
                };
                try {
                    const value = await promise;
                    update('success', typeof messages.success === 'function' ? messages.success(value) : messages.success);
                    return value;
                } catch (err) {
                    const fallback = err instanceof Error ? err.message : t('common.error');
                    update('error', typeof messages.error === 'function' ? messages.error(err) : (messages.error ?? fallback));
                    throw err;
                }
            },
        }),
        [show, dismiss, schedule, t],
    );

    return (
        <ToastContext.Provider value={api}>
            {children}
            <div
                className="no-print pointer-events-none fixed end-4 bottom-4 z-[70] flex w-[min(24rem,calc(100vw-2rem))] flex-col gap-2 sm:end-6 sm:bottom-6"
                role="region"
                aria-label={t('toast.region')}
            >
                {items.map((x) => (
                    <div
                        key={x.id}
                        role={x.tone === 'error' ? 'alert' : 'status'}
                        className="anim-pop glass pointer-events-auto flex items-start gap-3 rounded-2xl px-4 py-3 text-sm text-ink shadow-[var(--shadow-lg)]"
                    >
                        <span className="mt-0.5">{icons[x.tone]}</span>
                        <span className="min-w-0 flex-1 break-words">{x.message}</span>
                        {x.action ? (
                            <button
                                onClick={() => {
                                    x.action?.onClick();
                                    dismiss(x.id);
                                }}
                                className="shrink-0 rounded-md px-1.5 text-[13px] font-semibold text-accent hover:underline"
                            >
                                {x.action.label}
                            </button>
                        ) : null}
                        <button onClick={() => dismiss(x.id)} aria-label={t('common.dismiss')} className="-me-1 shrink-0 rounded-full p-1 text-ink-3 hover:bg-hover hover:text-ink">
                            <X className="size-3.5" aria-hidden />
                        </button>
                    </div>
                ))}
            </div>
        </ToastContext.Provider>
    );
}

export function useToast(): ToastApi {
    const ctx = useContext(ToastContext);
    if (!ctx) throw new Error('useToast must be used inside <ToastProvider>');
    return ctx;
}
