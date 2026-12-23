import type { ReactNode } from 'react';
import { Banknote } from 'lucide-react';
import { Badge, Card, EmptyState, Stat } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import { formatDate, formatMoney } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Props {
    summary: {
        totals: Record<'accrued' | 'approved' | 'paid', string>;
        lines: Array<{ id: string; order_no: string; status: 'accrued' | 'approved' | 'paid'; rate: string; basis: string; amount: string; accrued_at: string }>;
        payouts: Array<{ payout_no: string; from: string; to: string; amount: string; paid_at: string | null }>;
    };
    monthly: Array<{ month: string; orders: number; patients: number }>;
    currency: string;
}

const ROW = 'flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 text-[14px] sm:px-5';
const TONE = { accrued: 'warning', approved: 'accent', paid: 'success' } as const;

/** Read-only referral and commission summary: what the lab owes (accrued, approved) and what it has paid. Money is the lab's figure; nothing here can be edited. */
export default function DoctorCommissions({ summary, monthly, currency }: Props) {
    const { t } = useI18n();
    const money = (v: string) => formatMoney(v, currency);
    return (
        <DoctorShell title={t('dp.nav.commissions')} active="commissions">
            <h1 className="text-[24px] leading-8 font-bold tracking-tight text-ink">{t('dp.comm.title')}</h1>

            <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3" data-testid="comm-totals">
                {(['accrued', 'approved', 'paid'] as const).map((k) => <Stat key={k} label={t(`dp.comm.${k}` as MessageKey)} value={<span className="ltr-iso" data-testid={`comm-${k}`}>{money(summary.totals[k])}</span>} />)}
            </div>

            <Block title={t('dp.comm.lines')}>
                {summary.lines.length === 0 ? <EmptyState icon={Banknote} title={t('dp.comm.none')} description={t('dp.comm.noneHint')} /> : (
                    <ul className="divide-y divide-line" data-testid="comm-lines">
                        {summary.lines.map((l) => (
                            <li key={l.id} className={ROW}>
                                <span className="min-w-0 flex-1"><span className="ltr-iso font-medium text-ink">{l.order_no}</span> <span className="text-ink-3">{formatDate(l.accrued_at)} · {l.rate}</span></span>
                                <Badge tone={TONE[l.status]}>{t(`dp.comm.${l.status}` as MessageKey)}</Badge>
                                <span className="ltr-iso min-w-24 text-end font-medium tabular-nums">{money(l.amount)}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </Block>

            {summary.payouts.length > 0 ? (
                <Block title={t('dp.comm.payouts')}>
                    <ul className="divide-y divide-line">
                        {summary.payouts.map((p) => <li key={p.payout_no} className={ROW}><span className="min-w-0 flex-1"><span className="ltr-iso font-medium text-ink">{p.payout_no}</span> <span className="text-ink-3">{formatDate(p.from)} - {formatDate(p.to)}</span></span><span className="ltr-iso font-medium tabular-nums">{money(p.amount)}</span></li>)}
                    </ul>
                </Block>
            ) : null}

            <Block title={t('dp.monthly')}>
                <ul className="divide-y divide-line" data-testid="doctor-monthly">
                    {monthly.map((m) => <li key={m.month} className={ROW}><span className="ltr-iso flex-1 text-ink">{m.month}</span><span className="text-ink-2">{t('dp.monthly.row', { orders: m.orders, patients: m.patients })}</span></li>)}
                </ul>
            </Block>
            <p className="mt-4 px-1 text-[12px] text-ink-3">{t('dp.comm.note')}</p>
        </DoctorShell>
    );
}

function Block({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="mt-6">
            <h2 className="mb-2 px-1 text-[15px] font-semibold text-ink">{title}</h2>
            <Card className="overflow-hidden">{children}</Card>
        </section>
    );
}
