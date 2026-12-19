import { Link } from '@inertiajs/react';
import { Download, Eye, FileText, Mail, MessageCircle } from 'lucide-react';
import { Badge } from '@/components/ui';
import { StatusBadge } from '@/components/lab/badges';
import { ReleaseBadge } from '@/components/lab/ReleaseBadge';
import { ReportPrintMenu } from '@/components/print/ReportPrintMenu';
import { useFeature, usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { ReportRow } from '@/lib/lab/types';

const ACTION = 'inline-flex h-8 items-center gap-1.5 rounded-[10px] bg-surface px-3 text-[13px] font-medium text-ink shadow-sm transition hover:bg-hover active:scale-[0.98]';

/**
 * One separate report: number, the test or department it covers, status chips, signer, and its own View / Print / Download / WhatsApp / Email.
 * Every card has the same height and the same slots, so a list of reports reads as a tidy table of cards. Actions follow the permissions and
 * feature switches (WhatsApp off = no WhatsApp button; unreleased reports cannot be sent).
 */
export function ReportRowCard({ report: r, current }: { report: ReportRow; current?: boolean }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const waOn = useFeature('whatsapp');
    const name = r.group_label?.trim() || t('ui.rep.full');
    const sendable = r.status === 'final' && !r.held && can('reports.deliver');
    const pages = r.pages ? (r.pages === 1 ? t('ui.rep.page1') : t('ui.rep.pages', { n: r.pages })) : null;

    return (
        <li
            className={cn('flex min-h-[92px] flex-col gap-3 rounded-xl border bg-surface p-4 shadow-[0_1px_2px_rgb(0_0_0/0.04)] transition hover:border-line-strong md:flex-row md:items-center', current ? 'border-[var(--accent)]' : 'border-line')}
            data-testid="report-item"
            aria-current={current ? 'true' : undefined}
        >
            <div className="flex min-w-0 flex-1 items-center gap-3">
                <span className="grid size-10 shrink-0 place-items-center rounded-lg bg-active text-ink-2"><FileText className="size-5" aria-hidden /></span>
                <div className="min-w-0">
                    <div className="flex items-center gap-2">
                        <p className="min-w-0 truncate text-[15px] font-semibold text-ink">{name}</p>
                        <span className="flex shrink-0 items-center gap-1.5">{r.status === 'final' ? <ReleaseBadge r={r} /> : <StatusBadge status={r.status} />}
                        {r.is_partial ? <Badge tone="warning">{t('lab.reports.partial')}</Badge> : null}
                        {r.version > 1 ? <Badge tone="neutral">v{r.version}</Badge> : null}</span>
                    </div>
                    <p className="mt-0.5 flex flex-wrap items-center gap-x-2 text-[13px] text-ink-3">
                        <span className="ltr-iso font-mono text-ink-2">{r.report_no}</span>
                        {pages ? <span>{pages}</span> : null}
                        {r.signers && r.signers.length > 0 ? <span>{t('ui.rep.signer', { name: r.signers.join(', ') })}</span> : null}
                        {current ? <span className="font-medium text-accent">{t('ui.rep.here')}</span> : null}
                    </p>
                </div>
            </div>
            <div className="no-print flex flex-wrap items-center gap-2 md:w-[392px] md:shrink-0 md:justify-end" role="group" aria-label={t('ui.rep.actions', { no: r.report_no })}>
                {can('reports.view') && !current ? <Link href={r.urls?.view ?? `/reports/view/${r.id}`} className={ACTION} data-testid="report-view"><Eye className="size-4" aria-hidden />{t('ui.rep.view')}</Link> : null}
                <ReportPrintMenu reportId={r.id} size="sm" />
                {can('reports.print') ? <a href={r.urls?.download ?? `/reports/${r.id}/download`} className={ACTION} data-testid="report-download"><Download className="size-4" aria-hidden />{t('ui.rep.download')}</a> : null}
                {sendable && waOn ? <Link href={`/reports/view/${r.id}?send=whatsapp`} className={ACTION} data-testid="report-whatsapp"><MessageCircle className="size-4" aria-hidden />{t('ui.rep.whatsapp')}</Link> : null}
                {sendable ? <Link href={`/reports/view/${r.id}?send=email`} className={ACTION} data-testid="report-email"><Mail className="size-4" aria-hidden />{t('ui.rep.email')}</Link> : null}
            </div>
        </li>
    );
}
