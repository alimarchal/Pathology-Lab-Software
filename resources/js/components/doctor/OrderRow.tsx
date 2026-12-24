import { Download, Lock } from 'lucide-react';
import { Badge, buttonClass, type Tone } from '@/components/ui';
import { formatDate } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { DoctorOrder, Stage } from './types';

const TONE: Record<Stage, Tone> = { booked: 'neutral', collected: 'accent', processing: 'warning', ready: 'success', cancelled: 'danger' };

/** One referred patient's order: who, which stage, and the reports the doctor may open (or why not). A row of a divided list. */
export function OrderRow({ order }: { order: DoctorOrder }) {
    const { t } = useI18n();
    return (
        <li className="px-4 py-3.5 sm:px-5" data-testid="doctor-order">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="truncate text-[15px] font-semibold text-ink">{order.patient.name}</p>
                    <p className="text-[13px] text-ink-3">
                        {t(order.patient.sex === 'female' ? 'dp.sex.female' : order.patient.sex === 'male' ? 'dp.sex.male' : 'dp.sex.other')}, {t('dp.age', { n: order.patient.age })} · <span className="ltr-iso">{order.patient.mrn}</span> · <span className="ltr-iso">{order.order_no}</span> · {formatDate(order.ordered_at)}
                    </p>
                </div>
                <span className="flex shrink-0 flex-wrap justify-end gap-1.5" data-testid="stage-track" data-stage={order.stage}>
                    {order.priority !== 'routine' ? <Badge tone="warning">{order.priority}</Badge> : null}
                    <Badge tone={TONE[order.stage]} dot>{t(`dp.stage.${order.stage}` as MessageKey)}</Badge>
                </span>
            </div>
            {order.reports.length > 0 ? (
                <ul className="mt-2 flex flex-col gap-1.5">
                    {order.reports.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span className="min-w-0 flex-1 text-[13px] text-ink-2"><span className="ltr-iso">{r.report_no}</span>{r.group_label ? ` · ${r.group_label}` : ''}{r.version > 1 ? ` · ${t('dp.amended', { n: r.version })}` : ''}</span>
                            {r.can_download ? (
                                <a href={`/doctor/reports/${r.id}/pdf`} aria-label={`${t('dp.download')} ${r.report_no}`} className={buttonClass('secondary', 'md', 'max-sm:h-11')} data-testid="doctor-download">
                                    <Download className="size-4" aria-hidden />{t('dp.pdf')}
                                </a>
                            ) : (
                                <span className="inline-flex items-center gap-1.5 text-[13px] text-ink-3" data-testid="doctor-blocked"><Lock className="size-3.5 shrink-0" aria-hidden />{t(r.blocked_reason === 'confidential' ? 'dp.blocked.confidential' : 'dp.blocked.consent')}</span>
                            )}
                        </li>
                    ))}
                </ul>
            ) : null}
        </li>
    );
}
