import { useMemo } from 'react';
import { router } from '@inertiajs/react';
import { ArrowUpRight, Check, CheckCheck } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useInertiaList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { Badge, Button, useToast } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { notificationHref, type NotificationRow } from '@/lib/notifications';
import type { Paginated } from '@/types/shared';

const ONLY = ['notifications', 'unread', 'filters'];
const DEFAULTS = { sort: '-created_at' };
/** Event name as stored on the notification, with its label. */
const EVENTS: Readonly<Record<string, MessageKey>> = {
    critical_result: 'notif.event.critical_result', result_ready_to_verify: 'notif.event.result_ready_to_verify', result_ready_to_approve: 'notif.event.result_ready_to_approve',
    sample_rejected: 'notif.event.sample_rejected', stock_alert: 'notif.event.stock_alert', invoice_due: 'notif.event.invoice_due', shift_reminder: 'notif.event.shift_reminder',
    approval_requested: 'notif.event.approval_requested', approval_decided: 'notif.event.approval_decided', backup_failed: 'notif.event.backup_failed',
    period_requested: 'notif.event.period_requested', period_request_decided: 'notif.event.period_request_decided',
};

/** Insights > Notifications: everything the bell showed, with hidden filters and one obvious action per row (open it). */
export default function NotificationsIndex({ notifications, unread }: { notifications: Paginated<NotificationRow>; unread: number }) {
    const { t } = useI18n();
    const toast = useToast();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const eventName = (n: NotificationRow) => {
        const key = EVENTS[n.data.event];
        return key ? t(key) : n.data.event;
    };
    const label = (n: NotificationRow) => n.data.title ?? eventName(n);

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'unread', type: 'select', label: t('ia.notif.status'), options: [{ value: '1', label: t('ia.notif.unread') }] },
        { key: 'event', type: 'select', label: t('ia.notif.event'), options: Object.entries(EVENTS).map(([value, key]) => ({ value, label: t(key) })) },
        { key: 'date', type: 'dateRange', label: t('ia.notif.when'), fromKey: 'from', toKey: 'to' },
    ], [t]);

    const columns = useMemo<DataListColumn<NotificationRow>[]>(() => [
        { key: 'what', header: t('ia.notif.what'), required: true, card: 'title', cell: (n) => <span className={n.read_at ? 'text-ink-2' : 'font-semibold text-ink'}>{label(n)}</span>, value: (n) => label(n) },
        { key: 'event', header: t('ia.notif.event'), show: 'lg', card: 'subtitle', cell: (n) => eventName(n), value: (n) => eventName(n) },
        { key: 'when', header: t('ia.notif.when'), sortKey: 'created_at', cell: (n) => <span className="whitespace-nowrap">{formatDate(n.created_at, true)}</span>, value: (n) => formatDate(n.created_at, true) },
        { key: 'status', header: t('ia.notif.status'), sortKey: 'read_at', card: 'badge', cell: (n) => <Badge tone={n.read_at ? 'neutral' : 'accent'} dot>{n.read_at ? t('ia.notif.read') : t('ia.notif.unread')}</Badge>, value: (n) => (n.read_at ? t('ia.notif.read') : t('ia.notif.unread')) },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    ], [t]);

    const open = (n: NotificationRow) => {
        const href = notificationHref(n);
        if (!n.read_at) void api.post('/lab/notifications/read', { ids: [n.id] }).catch(() => undefined);
        if (href) router.visit(href);
        else router.reload({ only: ONLY });
    };
    /** Mark the given notifications read; without ids, all of them. */
    const mark = async (ids?: string[]) => {
        try {
            await api.post('/lab/notifications/read', ids ? { ids } : {});
            router.reload({ only: ONLY });
        } catch {
            toast.error(t('common.error'));
        }
    };

    return (
        <AppLayout title={t('nav.i.notifications')}>
            <DataList<NotificationRow>
                id="notifications" title={t('nav.i.notifications')} list={list} rows={notifications.data} meta={notifications} rowKey={(n) => n.id} filters={filters} columns={columns}
                onRowClick={open} noServerPdf quickKey="unread"
                rowActions={(n) => [
                    { key: 'open', label: t('cn.notif.open'), icon: <ArrowUpRight className="size-4 text-ink-3" aria-hidden />, onClick: () => open(n), hidden: !notificationHref(n) },
                    { key: 'read', label: t('cn.notif.markRead'), icon: <Check className="size-4 text-ink-3" aria-hidden />, onClick: () => void mark([n.id]), hidden: Boolean(n.read_at) },
                ]}
                toolbar={<Button icon={<CheckCheck className="size-4" aria-hidden />} disabled={unread === 0} onClick={() => void mark()} data-testid="notif-mark-all">{t('ia.notif.markAll')}</Button>}
                emptyTitle={t('ia.notif.empty')} emptyDescription={t('ia.notif.emptyHint')}
            />
        </AppLayout>
    );
}
