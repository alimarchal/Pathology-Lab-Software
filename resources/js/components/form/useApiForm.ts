import { useCallback, useState } from 'react';
import { HttpError, http } from '@/lib/http';

type Method = 'POST' | 'PUT' | 'PATCH' | 'DELETE';

export interface ApiForm<T extends Record<string, unknown>> {
    data: T;
    set: <K extends keyof T>(key: K, value: T[K]) => void;
    setData: (next: T) => void;
    /** First message per field, from Laravel 422 `errors` (nested keys like `items.0.id` preserved). */
    errors: Record<string, string>;
    /** Non-field failure (403, business rule `reason`, network). */
    formError: string | null;
    reason: string | null;
    processing: boolean;
    submit: <R>(method: Method, url: string, extra?: Record<string, unknown>) => Promise<R>;
    clearErrors: () => void;
}

/**
 * Form state for JSON endpoints (quick-create sheets, dialogs). Mirrors Inertia's `useForm` surface so <Field error={errors.x}> works the same.
 * 422 -> `errors`; other failures -> `formError` + `reason` (stable backend business code); the promise rejects with HttpError so callers can branch.
 */
export function useApiForm<T extends Record<string, unknown>>(initial: T): ApiForm<T> {
    const [data, setData] = useState<T>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);
    const [reason, setReason] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);

    const set = useCallback(<K extends keyof T>(key: K, value: T[K]) => {
        setData((d) => ({ ...d, [key]: value }));
        setErrors((e) => {
            if (!(key as string in e)) return e;
            const { [key as string]: _drop, ...rest } = e;
            return rest;
        });
    }, []);

    const submit = useCallback(
        async <R,>(method: Method, url: string, extra?: Record<string, unknown>): Promise<R> => {
            setProcessing(true);
            setErrors({});
            setFormError(null);
            setReason(null);
            try {
                return await http<R>(method, url, { body: { ...data, ...extra } });
            } catch (e) {
                if (e instanceof HttpError) {
                    if (e.status === 422 && Object.keys(e.errors).length) setErrors(e.firstErrors);
                    else {
                        setFormError(e.message);
                        setReason(e.reason);
                    }
                } else setFormError(e instanceof Error ? e.message : 'Error');
                throw e;
            } finally {
                setProcessing(false);
            }
        },
        [data],
    );

    return { data, set, setData, errors, formError, reason, processing, submit, clearErrors: () => { setErrors({}); setFormError(null); } };
}
