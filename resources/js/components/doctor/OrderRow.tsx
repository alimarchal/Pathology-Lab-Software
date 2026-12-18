import { Download, Lock } from 'lucide-react';
import { Badge } from '@/components/ui';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { DoctorOrder, Stage } from './types';

const STEPS: Stage[] = ['booked', 'collected', 'processing', 'ready'];

/** Four-step progress of an order: booked, collected, processing, ready. Text plus a bar, so it reads without colour. */
export function StageTrack({ stage }: { stage: Stage }) {
    const { t } = useI18n();
    if (stage === 'cancelled') return <Badge tone="danger">{t('dp.stage.cancelled')}</Badge>;
    const at = STEPS.indexOf(stage);
    return (
        <div className="min-w-0" data-testid="stage-track" data-stage={stage}>
            <ol className="flex gap-1" aria-label={t('dp.stage.label')}>
                {STEPS.map((s, i) => <li key={s} className={cn('h-1.5 flex-1 rounded-full', i <= at ? (stage === 'ready' ? 'bg-success' : 'bg-accent') : 'bg-active')} aria-hidden />)}
            </ol>
            <p className="mt-1 text-[13px] font-medium text-ink-2">{t(`dp.stage.${stage}` as MessageKey)}</p>
        </div>
    );
}

/** One referred patient's order with its stage and the reports the doctor may open (or why not). */
export function OrderRow({ order }: { order: DoctorOrder }) {
    const { t } = useI18n();
    return (
        <li className="rounded-2xl bg-surface p-4 shadow-sm" data-testid="doctor-order">
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
                <div className="min-w-0">
                    <p className="truncate text-[15px] font-semibold text-ink">{order.patient.name}</p>
                    <p className="text-[13px] text-ink-3">
                        {t(order.patient.sex === 'female' ? 'dp.sex.female' : order.patient.sex === 'male' ? 'dp.sex.male' : 'dp.sex.other')}, {t('dp.age', { n: order.patient.age })} · <span className="ltr-iso">{order.patient.mrn}</span>
                    </p>
                </div>
                <p className="text-[13px] text-ink-3"><span className="ltr-iso font-medium text-ink-2">{order.order_no}</span> · {formatDate(order.ordered_at)}{order.priority !== 'routine' ? <> · <Badge tone="warning">{order.priority}</Badge></> : null}</p>
            </div>
            <div className="mt-3"><StageTrack stage={order.stage} /></div>
            {order.reports.length > 0 ? (
                <ul className="mt-3 flex flex-col gap-2 border-t border-line pt-3">
                    {order.reports.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center gap-2">
                            <span className="min-w-0 flex-1 text-[13px] text-ink-2"><span className="ltr-iso font-medium">{r.report_no}</span>{r.group_label ? ` · ${r.group_label}` : ''}{r.version > 1 ? ` · ${t('dp.amended', { n: r.version })}` : ''}</span>
                            {r.can_download ? (
                                <a href={`/doctor/reports/${r.id}/pdf`} className="inline-flex h-10 items-center gap-2 rounded-[10px] bg-accent-solid px-4 text-sm font-medium text-white" data-testid="doctor-download">
                                    <Download className="size-4" aria-hidden />{t('dp.download')}
                                </a>
                            ) : (
                                <span className="inline-flex items-center gap-1.5 rounded-[10px] bg-active px-3 py-2 text-[13px] text-ink-2" data-testid="doctor-blocked"><Lock className="size-3.5" aria-hidden />{t(r.blocked_reason === 'confidential' ? 'dp.blocked.confidential' : 'dp.blocked.consent')}</span>
                            )}
                        </li>
                    ))}
                </ul>
            ) : null}
        </li>
    );
}
