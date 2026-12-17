import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';
import { AlertCircle, CheckCircle2, Info } from 'lucide-react';

type ToastTone = 'success' | 'error' | 'info';
interface ToastItem {
    id: number;
    tone: ToastTone;
    message: string;
}
interface ToastApi {
    show: (message: string, tone?: ToastTone) => void;
}

const ToastContext = createContext<ToastApi | null>(null);

const icons: Record<ToastTone, ReactNode> = {
    success: <CheckCircle2 className="size-[18px] text-success" />,
    error: <AlertCircle className="size-[18px] text-danger" />,
    info: <Info className="size-[18px] text-accent" />,
};

export function ToastProvider({ children }: { children: ReactNode }) {
    const [items, setItems] = useState<ToastItem[]>([]);

    const show = useCallback((message: string, tone: ToastTone = 'info') => {
        const id = Date.now() + Math.random();
        setItems((prev) => [...prev, { id, tone, message }]);
        window.setTimeout(() => setItems((prev) => prev.filter((t) => t.id !== id)), 4000);
    }, []);

    const api = useMemo<ToastApi>(() => ({ show }), [show]);

    return (
        <ToastContext.Provider value={api}>
            {children}
            <div className="pointer-events-none fixed right-6 bottom-6 z-[70] flex flex-col gap-2" role="status" aria-live="polite">
                {items.map((t) => (
                    <div key={t.id} className="anim-pop glass pointer-events-auto flex items-center gap-3 rounded-xl px-4 py-3 text-sm text-ink shadow-[var(--shadow-md)]">
                        {icons[t.tone]}
                        {t.message}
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
