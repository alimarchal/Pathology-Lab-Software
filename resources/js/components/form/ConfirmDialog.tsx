import { createContext, useCallback, useContext, useMemo, useRef, useState, type ReactNode } from 'react';
import { CircleHelp, TriangleAlert } from 'lucide-react';
import { Button, Sheet, Textarea } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

export interface ConfirmOptions {
    title: string;
    description?: string;
    confirmLabel?: string;
    cancelLabel?: string;
    /** Red confirm button for destructive actions. */
    danger?: boolean;
    /** Ask for a reason (audit trail: cancels, waivers, refunds, amendments...). */
    reason?: { label?: string; required?: boolean; minLength?: number };
}

export type ConfirmResult = { confirmed: false } | { confirmed: true; reason: string };

type ConfirmFn = (options: ConfirmOptions) => Promise<ConfirmResult>;
const ConfirmContext = createContext<ConfirmFn | null>(null);

interface Pending {
    options: ConfirmOptions;
    resolve: (r: ConfirmResult) => void;
}

/** Imperative confirm dialog: `const ok = await confirm({ title, reason: { required: true } })`. Provided once in withProviders(). */
export function ConfirmProvider({ children }: { children: ReactNode }) {
    const { t } = useI18n();
    const [pending, setPending] = useState<Pending | null>(null);
    const [reason, setReason] = useState('');
    const [touched, setTouched] = useState(false);
    const current = useRef<Pending | null>(null);

    const confirm = useCallback<ConfirmFn>((options) => {
        return new Promise<ConfirmResult>((resolve) => {
            const p = { options, resolve };
            current.current = p;
            setReason('');
            setTouched(false);
            setPending(p);
        });
    }, []);

    const settle = useCallback((result: ConfirmResult) => {
        current.current?.resolve(result);
        current.current = null;
        setPending(null);
    }, []);

    const o = pending?.options;
    const min = o?.reason?.minLength ?? 3;
    const needs = Boolean(o?.reason?.required);
    const invalid = needs && reason.trim().length < min;

    const submit = () => {
        setTouched(true);
        if (invalid) return;
        settle({ confirmed: true, reason: reason.trim() });
    };

    const api = useMemo(() => confirm, [confirm]);

    return (
        <ConfirmContext.Provider value={api}>
            {children}
            <Sheet
                open={pending !== null}
                onClose={() => settle({ confirmed: false })}
                placement="center"
                title={o?.title ?? ''}
                description={o?.description ?? (o?.reason ? undefined : t('confirm.sure'))}
                icon={
                    <span className={cn('grid size-12 place-items-center rounded-full', o?.danger ? 'bg-danger-soft text-danger' : 'bg-accent-soft text-accent')}>
                        {o?.danger ? <TriangleAlert className="size-6" aria-hidden /> : <CircleHelp className="size-6" aria-hidden />}
                    </span>
                }
                footer={
                    <>
                        <Button onClick={() => settle({ confirmed: false })}>{o?.cancelLabel ?? t('common.cancel')}</Button>
                        <Button variant={o?.danger ? 'danger' : 'primary'} onClick={submit} data-testid="confirm-ok">
                            {o?.confirmLabel ?? t('common.confirm')}
                        </Button>
                    </>
                }
            >
                {o?.reason ? (
                    <Textarea
                        label={o.reason.label ?? t('confirm.reason')}
                        value={reason}
                        required={needs}
                        data-autofocus
                        onChange={(e) => setReason(e.target.value)}
                        error={touched && invalid ? t('confirm.reasonMin', { n: min }) : undefined}
                    />
                ) : null}
            </Sheet>
        </ConfirmContext.Provider>
    );
}

export function useConfirm(): ConfirmFn {
    const ctx = useContext(ConfirmContext);
    if (!ctx) throw new Error('useConfirm must be used inside <ConfirmProvider>');
    return ctx;
}
