import { useEffect } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Bell, CheckCheck } from 'lucide-react';
import { Button, EmptyState, Popover, Skeleton, useToast } from '@/components/ui';
import { loadNotifications, markRead, refreshUnread, notificationHref, startPolling, useNotifications, type NotificationRow } from '@/lib/notifications';
import { createEchoAdapter, notificationChannel } from '@/lib/realtime';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import { relativeTime } from '@/lib/format';
import type { SharedProps } from '@/types/shared';

const EVENT_LABELS: Record<string, MessageKey> = {
    critical_result: 'notif.event.critical_result',
    result_ready_to_verify: 'notif.event.result_ready_to_verify',
    result_ready_to_approve: 'notif.event.result_ready_to_approve',
    sample_rejected: 'notif.event.sample_rejected',
    stock_alert: 'notif.event.stock_alert',
    invoice_due: 'notif.event.invoice_due',
    shift_reminder: 'notif.event.shift_reminder',
    approval_requested: 'notif.event.approval_requested',
    approval_decided: 'notif.event.approval_decided',
    backup_failed: 'notif.event.backup_failed',
    period_requested: 'notif.event.period_requested',
    period_request_decided: 'notif.event.period_request_decided',
};

/** Bell with unread badge. Polls GET /lab/notifications/unread-count every ~25 s; an Echo/Reverb adapter is added when the server flags `realtime`. */
export function NotificationBell() {
    const { t } = useI18n();
    const toast = useToast();
    const auth = usePage<SharedProps>().props.auth;
    const state = useNotifications();
    const userId = auth?.user.id;
    const companyId = auth?.company?.id;

    useEffect(() => {
        if (!userId) return;
        return startPolling(() => toast.info(t('notif.new')));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [userId]);

    useEffect(() => {
        if (!state.realtime || !userId || !companyId) return;
        const adapter = createEchoAdapter();
        return adapter?.subscribe(notificationChannel(companyId, userId), '.lab.notification', () => void refreshUnread());
    }, [state.realtime, userId, companyId]);

    if (!auth) return null;

    const open = (n: NotificationRow, close: () => void) => {
        const href = notificationHref(n);
        void markRead([n.id]).catch(() => toast.error(t('common.error')));
        close();
        if (href) router.visit(href);
    };

    const label = state.unread > 0 ? t('notif.bell.unread', { n: state.unread }) : t('notif.bell');

    return (
        <Popover
            label={t('notif.title')}
            align="end"
            className="no-print"
            panelClassName="w-[22rem] p-0"
            trigger={(p, { open: isOpen }) => (
                <button
                    {...p}
                    onClick={() => {
                        if (!isOpen) void loadNotifications();
                        p.onClick();
                    }}
                    aria-label={label}
                    className="relative grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover"
                >
                    <Bell className="size-[18px]" aria-hidden />
                    {state.unread > 0 ? (
                        <span className="absolute -top-0.5 -end-0.5 grid min-w-[18px] place-items-center rounded-full bg-danger-solid px-1 text-[10px] leading-[18px] font-semibold text-white ring-2 ring-[var(--surface)]" data-testid="bell-badge">
                            {state.unread > 99 ? '99+' : state.unread}
                        </span>
                    ) : null}
                </button>
            )}
        >
            {({ close }) => (
                <div>
                    <div className="flex items-center justify-between gap-2 px-4 py-3">
                        <h2 className="text-[15px] font-semibold text-ink">{t('notif.title')}</h2>
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={state.unread === 0}
                            icon={<CheckCheck className="size-4" aria-hidden />}
                            onClick={() => void markRead().catch(() => toast.error(t('common.error')))}
                        >
                            {t('notif.markAll')}
                        </Button>
                    </div>
                    <div className="max-h-[22rem] overflow-auto border-t border-line">
                        {state.loading && state.items.length === 0 ? (
                            <div className="flex flex-col gap-2 p-4">
                                <Skeleton className="h-10" />
                                <Skeleton className="h-10" />
                            </div>
                        ) : state.error && state.items.length === 0 ? (
                            <p className="p-4 text-[13px] text-danger" role="alert">{t('common.loadError')}</p>
                        ) : state.items.length === 0 ? (
                            <EmptyState icon={Bell} title={t('notif.empty')} />
                        ) : (
                            <ul>
                                {state.items.map((n) => {
                                    const ek = EVENT_LABELS[n.data.event];
                                    return (
                                        <li key={n.id} className="border-b border-line last:border-b-0">
                                            <button onClick={() => open(n, close)} className="flex w-full items-start gap-3 px-4 py-3 text-start transition hover:bg-hover">
                                                <span className={cn('mt-1.5 size-2 shrink-0 rounded-full', n.read_at ? 'bg-transparent' : 'bg-accent')} aria-hidden />
                                                <span className="min-w-0 flex-1">
                                                    <span className={cn('block text-[13px] text-ink', !n.read_at && 'font-semibold')}>{n.data.title ?? (ek ? t(ek) : n.data.event)}</span>
                                                    <span className="block text-[12px] text-ink-3">
                                                        {ek ? `${t(ek)} · ` : ''}
                                                        {relativeTime(n.created_at)}
                                                    </span>
                                                </span>
                                                {n.read_at ? null : <span className="sr-only">{t('notif.unread')}</span>}
                                            </button>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </div>
                    <div className="border-t border-line p-2">
                        <Link href="/lab/notifications" onClick={close} className="flex h-9 items-center justify-center rounded-lg text-[13px] font-medium text-accent hover:bg-hover" data-testid="bell-view-all">{t('ia.notif.viewAll')}</Link>
                    </div>
                </div>
            )}
        </Popover>
    );
}
