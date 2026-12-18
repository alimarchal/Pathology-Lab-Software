import { useMemo } from 'react';
import { router } from '@inertiajs/react';
import { CheckCheck } from 'lucide-react';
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
const EVENTS = ['critical_result', 'result_ready_to_verify', 'result_ready_to_approve', 'sample_rejected', 'stock_alert', 'invoice_due', 'shift_reminder', 'approval_requested', 'approval_decided'] as const;

/** Insights > Notifications: everything the bell showed, with hidden filters and one obvious action per row (open it). */
export default function NotificationsIndex({ notifications, unread }: { notifications: Paginated<NotificationRow>; unread: number }) {
    const { t } = useI18n();
    const toast = useToast();
    const list = useInertiaList({ only: ONLY, defaults: DEFAULTS });
    const label = (n: NotificationRow) => {
        const known = (EVENTS as ReadonlyArray<string>).includes(n.data.event) ? t(`notif.event.${n.data.event}` as MessageKey) : n.data.event;
        return n.data.title ?? known;
    };

    const filters = useMemo<FilterDef[]>(() => [
        { key: 'unread', type: 'boolean', label: t('ia.notif.unreadOnly') },
        { key: 'event', type: 'select', label: t('ia.notif.event'), options: EVENTS.map((e) => ({ value: e, label: t(`notif.event.${e}` as MessageKey) })) },
        { key: 'date', type: 'dateRange', label: t('ia.notif.when'), fromKey: 'from', toKey: 'to' },
    ], [t]);

    const columns = useMemo<DataListColumn<NotificationRow>[]>(() => [
        { key: 'what', header: t('ia.notif.what'), required: true, card: 'title', cell: (n) => <span className={n.read_at ? 'text-ink-2' : 'font-semibold text-ink'}>{label(n)}</span>, value: (n) => label(n) },
        { key: 'event', header: t('ia.notif.event'), show: 'lg', card: 'subtitle', cell: (n) => ((EVENTS as ReadonlyArray<string>).includes(n.data.event) ? t(`notif.event.${n.data.event}` as MessageKey) : n.data.event), value: (n) => n.data.event },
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
    const markAll = async () => {
        try {
            await api.post('/lab/notifications/read', {});
            router.reload({ only: ONLY });
        } catch {
            toast.error(t('common.error'));
        }
    };

    return (
        <AppLayout title={t('nav.i.notifications')} wide>
            <DataList<NotificationRow>
                id="notifications" title={t('nav.i.notifications')} list={list} rows={notifications.data} meta={notifications} rowKey={(n) => n.id} filters={filters} columns={columns}
                onRowClick={open} noServerPdf
                toolbar={<Button icon={<CheckCheck className="size-4" aria-hidden />} disabled={unread === 0} onClick={() => void markAll()} data-testid="notif-mark-all">{t('ia.notif.markAll')}</Button>}
                emptyTitle={t('ia.notif.empty')} emptyDescription={t('ia.notif.emptyHint')}
            />
        </AppLayout>
    );
}
