import { useCallback, useState } from 'react';
import { router } from '@inertiajs/react';
import { useToast, type Tone } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';

/** Laravel paginator as Inertia hands it over. */
export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    per_page: number;
}

export const CLAIM_TONE: Record<string, Tone> = {
    draft: 'neutral', ready: 'accent', submitted: 'accent', acknowledged: 'accent', under_review: 'warning', approved: 'success', partially_approved: 'warning', rejected: 'danger',
    paid: 'success', partially_paid: 'warning', closed: 'neutral', appealed: 'warning', resubmitted: 'accent', cancelled: 'neutral',
};

export const KINDS = ['private_insurer', 'tpa', 'government_scheme', 'employer', 'takaful'] as const;

/** Money fields arrive as decimal strings; keep them as text, show as-is with thousands separators. */
export function amount(v: string | number | null | undefined): string {
    if (v === null || v === undefined || v === '') return '0.00';
    const n = Number(v);
    return Number.isNaN(n) ? String(v) : new Intl.NumberFormat('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n);
}

/** Run a JSON action: toast the outcome (the server wording is plain English) and reload the page data. */
export function useAct(reload: () => void = () => router.reload()) {
    const toast = useToast();
    const { t } = useI18n();
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const act = useCallback(
        async (method: 'post' | 'put', url: string, body?: unknown, onDone?: (res: unknown) => void): Promise<boolean> => {
            setBusy(true);
            setErrors({});
            try {
                const res = await (method === 'post' ? api.post<{ message?: string }>(url, body) : api.put<{ message?: string }>(url, body));
                toast.success(res?.message ?? t('ins.saved'));
                onDone?.(res);
                reload();
                return true;
            } catch (e) {
                if (e instanceof HttpError) {
                    setErrors(e.firstErrors);
                    toast.error(e.message);
                } else toast.error(t('ins.failed'));
                return false;
            } finally {
                setBusy(false);
            }
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [toast, t],
    );
    return { act, busy, errors, setErrors };
}
