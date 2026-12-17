import { useSyncExternalStore } from 'react';
import { api } from '@/lib/http';
import type { Paginated } from '@/types/shared';

export interface NotificationRow {
    id: string;
    read_at: string | null;
    created_at: string;
    data: { event: string; title?: string; [key: string]: unknown };
}

export interface NotificationState {
    unread: number;
    latestAt: string | null;
    realtime: boolean;
    items: NotificationRow[];
    loading: boolean;
    error: string | null;
}

const POLL_MS = 25_000;
let state: NotificationState = { unread: 0, latestAt: null, realtime: false, items: [], loading: false, error: null };
const listeners = new Set<() => void>();
let timer: number | undefined;
let subscribers = 0;
let newHandler: ((count: number) => void) | null = null;

function set(patch: Partial<NotificationState>): void {
    state = { ...state, ...patch };
    listeners.forEach((l) => l());
}

export async function refreshUnread(): Promise<void> {
    try {
        const res = await api.get<{ data: { unread: number; latest_at: string | null; realtime: boolean } }>('/lab/notifications/unread-count');
        const before = state.unread;
        set({ unread: res.data.unread, latestAt: res.data.latest_at, realtime: res.data.realtime, error: null });
        if (res.data.unread > before && before >= 0 && started) newHandler?.(res.data.unread - before);
        started = true;
    } catch (e) {
        set({ error: e instanceof Error ? e.message : 'error' });
    }
}
let started = false;

export async function loadNotifications(): Promise<void> {
    set({ loading: true });
    try {
        const res = await api.get<{ notifications: Paginated<NotificationRow> }>('/lab/notifications', { per_page: 15 });
        set({ items: res.notifications.data, loading: false, error: null });
    } catch (e) {
        set({ loading: false, error: e instanceof Error ? e.message : 'error' });
    }
}

export async function markRead(ids?: string[]): Promise<void> {
    const before = state;
    const now = new Date().toISOString();
    // optimistic update, rolled back if the request fails
    set({
        items: state.items.map((n) => (!ids || ids.includes(n.id) ? { ...n, read_at: n.read_at ?? now } : n)),
        unread: ids ? Math.max(0, state.unread - state.items.filter((n) => ids.includes(n.id) && !n.read_at).length) : 0,
    });
    try {
        await api.post('/lab/notifications/read', ids ? { ids } : {});
    } catch (e) {
        set({ items: before.items, unread: before.unread });
        throw e;
    }
}

function schedule(): void {
    window.clearTimeout(timer);
    // jitter so many open tabs do not poll in lock-step; slower once a realtime channel covers us
    const base = state.realtime && window.Echo ? POLL_MS * 4 : POLL_MS;
    timer = window.setTimeout(async () => {
        if (!document.hidden) await refreshUnread();
        if (subscribers > 0) schedule();
    }, base + Math.random() * 5000);
}

const onVisible = () => {
    if (!document.hidden) void refreshUnread();
};

/** Start polling while at least one subscriber (the bell) is mounted. `onNew` fires when the unread count rises. */
export function startPolling(onNew: (count: number) => void): () => void {
    newHandler = onNew;
    if (subscribers++ === 0) {
        void refreshUnread();
        schedule();
        document.addEventListener('visibilitychange', onVisible);
    }
    return () => {
        if (--subscribers === 0) {
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
            started = false;
        }
    };
}

export function useNotifications(): NotificationState {
    return useSyncExternalStore(
        (cb) => {
            listeners.add(cb);
            return () => listeners.delete(cb);
        },
        () => state,
        () => state,
    );
}

type LinkBuilder = (data: NotificationRow['data']) => string | null;
const str = (v: unknown): string | null => (typeof v === 'string' && v !== '' ? v : null);

const LINKS: Record<string, LinkBuilder> = {
    critical_result: (d) => (str(d.order_id) ? `/lab/orders/${str(d.order_id)}/results` : '/lab/results?filter[pending_critical_call]=1'),
    result_ready_to_verify: (d) => (str(d.order_id) ? `/lab/orders/${str(d.order_id)}/results` : '/approvals/queue'),
    result_ready_to_approve: (d) => (str(d.order_id) ? `/lab/orders/${str(d.order_id)}/results` : '/approvals/queue'),
    sample_rejected: () => '/samples/collect',
    stock_alert: () => '/inventory',
    invoice_due: (d) => (str(d.invoice_id) ? `/lab/invoices/${str(d.invoice_id)}` : '/billing'),
    shift_reminder: () => '/billing',
    approval_requested: () => '/lab/approvals',
    approval_decided: () => '/lab/approvals',
};

/** Where a notification leads. Pages may register their own with `registerNotificationLink` (e.g. once a real screen exists). */
export function registerNotificationLink(event: string, builder: LinkBuilder): void {
    LINKS[event] = builder;
}

export function notificationHref(n: NotificationRow): string | null {
    const explicit = str(n.data.url);
    if (explicit?.startsWith('/')) return explicit;
    return LINKS[n.data.event]?.(n.data) ?? null;
}
