import { usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import type { Tone } from '@/components/ui';
import { formatMoney } from '@/lib/format';
import { t, type MessageKey } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

/** Money in the company currency: `const money = useMoney(); money('1250')` -> `PKR 1,250.00`. */
export function useMoney(): (v: string | number | null | undefined) => string {
    const currency = usePage<SharedProps>().props.auth?.company?.currency ?? 'PKR';
    return useCallback((v) => formatMoney(v, currency), [currency]);
}

/** Compact age from a date of birth: `34 y`, `7 m`, `12 d`. */
export function ageLabel(dob: string | null | undefined): string {
    if (!dob) return '';
    const d = new Date(dob);
    if (Number.isNaN(d.getTime())) return '';
    const now = new Date();
    let years = now.getFullYear() - d.getFullYear();
    const beforeBirthday = now.getMonth() < d.getMonth() || (now.getMonth() === d.getMonth() && now.getDate() < d.getDate());
    if (beforeBirthday) years -= 1;
    if (years >= 2) return t('cn.age.years', { n: years });
    const months = years * 12 + (now.getMonth() - d.getMonth()) - (now.getDate() < d.getDate() ? 1 : 0);
    if (months >= 1) return t('cn.age.months', { n: months });
    return t('cn.age.days', { n: Math.max(0, Math.floor((now.getTime() - d.getTime()) / 86400000)) });
}

const ORDER_TONE: Record<string, Tone> = { registered: 'accent', sample_collected: 'accent', in_progress: 'warning', completed: 'success', cancelled: 'danger' };
const INVOICE_TONE: Record<string, Tone> = { issued: 'warning', partially_paid: 'warning', paid: 'success', void: 'danger', draft: 'neutral', credit: 'accent' };
const APPROVAL_TONE: Record<string, Tone> = { pending: 'warning', approved: 'success', rejected: 'danger', cancelled: 'neutral' };
const SAMPLE_TONE: Record<string, Tone> = { pending: 'neutral', collected: 'accent', received: 'success', rejected: 'danger', in_progress: 'warning' };

export function toneFor(group: 'order' | 'invoice' | 'approval' | 'sample', status: string): Tone {
    const map = group === 'order' ? ORDER_TONE : group === 'invoice' ? INVOICE_TONE : group === 'approval' ? APPROVAL_TONE : SAMPLE_TONE;
    return map[status] ?? 'neutral';
}

const STATUS_KEYS: Record<string, MessageKey> = {
    registered: 'cn.status.registered', sample_collected: 'cn.status.sample_collected', in_progress: 'cn.status.in_progress', completed: 'cn.status.completed', cancelled: 'cn.status.cancelled',
    issued: 'cn.status.issued', partially_paid: 'cn.status.partially_paid', paid: 'cn.status.paid', void: 'cn.status.void', draft: 'cn.status.draft',
    pending: 'cn.status.pending', approved: 'cn.status.approved', rejected: 'cn.status.rejected', collected: 'cn.status.collected', received: 'cn.status.received',
    open: 'cn.status.open', closed: 'cn.status.closed', posted: 'cn.status.posted', accrued: 'cn.status.accrued', final: 'cn.status.final',
};

/** Human label for a status code, falling back to Title Case of the code. */
export function statusLabel(status: string): string {
    const key = STATUS_KEYS[status];
    return key ? t(key) : status.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}

const METHOD_KEYS: Record<string, MessageKey> = {
    cash: 'cn.method.cash', card: 'cn.method.card', bank_transfer: 'cn.method.bank_transfer', cheque: 'cn.method.cheque', wallet: 'cn.method.wallet', online: 'cn.method.online',
};
export function methodLabel(method: string): string {
    const key = METHOD_KEYS[method];
    return key ? t(key) : method;
}

const PRIORITY_KEYS: Record<string, MessageKey> = { routine: 'cn.priority.routine', urgent: 'cn.priority.urgent', stat: 'cn.priority.stat' };
export function priorityLabel(p: string): string {
    const key = PRIORITY_KEYS[p];
    return key ? t(key) : p;
}

/** Stable backend business codes -> friendlier, translated text. Unknown codes fall back to the server message. */
const REASON_KEYS: Record<string, MessageKey> = {
    shift_required: 'cn.reason.shift_required', coupon_invalid: 'cn.reason.coupon_invalid', coupon_expired: 'cn.reason.coupon_expired', coupon_exhausted: 'cn.reason.coupon_exhausted',
    coupon_patient_limit: 'cn.reason.coupon_patient_limit', coupon_minimum: 'cn.reason.coupon_minimum', coupon_not_applicable: 'cn.reason.coupon_not_applicable',
    coupon_corporate_mismatch: 'cn.reason.coupon_corporate_mismatch', coupon_referrer_mismatch: 'cn.reason.coupon_referrer_mismatch', overpayment: 'cn.reason.overpayment',
    order_locked: 'cn.reason.order_locked', self_approval: 'cn.reason.self_approval', shift_already_open: 'cn.reason.shift_already_open', nothing_to_pay: 'cn.reason.nothing_to_pay',
};
export function reasonText(reason: string | null | undefined, fallback: string): string {
    const key = reason ? REASON_KEYS[reason] : undefined;
    return key ? t(key) : fallback;
}
