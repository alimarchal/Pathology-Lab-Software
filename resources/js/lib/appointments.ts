import { useEffect } from 'react';
import { router } from '@inertiajs/react';
import { t, type MessageKey } from '@/lib/i18n';
import { intlLocale } from '@/lib/format';
import type { Tone } from '@/components/ui';
import type { AptStatus, AptType, AptSource } from '@/types/appointments';

const TONE: Record<AptStatus, Tone> = {
    requested: 'warning', confirmed: 'accent', reminded: 'accent', rescheduled: 'warning', arrived: 'success', dispatched: 'accent', collected: 'success', completed: 'success', cancelled: 'danger', no_show: 'danger',
};

export const statusTone = (s: AptStatus): Tone => TONE[s] ?? 'neutral';
export const aptStatus = (s: string): string => t(`apt.status.${s}` as MessageKey);
export const aptType = (s: AptType | string): string => t(`apt.type.${s}` as MessageKey);
export const aptSource = (s: AptSource | string): string => t(`apt.source.${s}` as MessageKey);

/** HH:MM from "HH:MM:SS" or "HH:MM". */
export const hm = (v: string | null | undefined): string => (v ? v.slice(0, 5) : '');

/** Local YYYY-MM-DD of today (the browser's day; the server cuts days in the company timezone, which matches at the counter). */
export const today = (): string => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

/** The API sends dates as `Y-m-d` or a full ISO timestamp; screens always want `Y-m-d`. */
export const ymd = (v: string): string => v.slice(0, 10);

export function shiftDay(date: string, days: number): string {
    const d = new Date(`${ymd(date)}T00:00:00`);
    d.setDate(d.getDate() + days);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

export function dayLabel(date: string): string {
    return new Intl.DateTimeFormat(intlLocale(), { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${ymd(date)}T00:00:00`));
}

/** Event name used by the global launcher: any screen can open the quick-book drawer, optionally prefilled. */
export const QUICK_BOOK_EVENT = 'quick-book:open';
export interface QuickBookPrefill {
    date?: string;
    slot_start?: string;
    type?: AptType;
    resource_id?: string;
    patient_id?: string;
}
export const openQuickBook = (prefill?: QuickBookPrefill): void => {
    window.dispatchEvent(new CustomEvent<QuickBookPrefill | undefined>(QUICK_BOOK_EVENT, { detail: prefill }));
};

export const APT_CHANGED_EVENT = 'apt:changed';

/** Reload the page's server props whenever the quick-book drawer saves a booking. */
export function useAptRefresh(only?: string[]): void {
    useEffect(() => {
        const on = () => router.reload({ only, preserveScroll: true } as Parameters<typeof router.reload>[0]);
        window.addEventListener(APT_CHANGED_EVENT, on);
        return () => window.removeEventListener(APT_CHANGED_EVENT, on);
    }, [only]);
}
