import { Banknote } from 'lucide-react';
import { Badge, Card, EmptyState } from '@/components/ui';
import { DoctorShell } from '@/components/doctor/DoctorShell';
import type { StageCounts } from '@/components/doctor/types';
import { formatDate, formatMoney } from '@/lib/format';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Props {
    summary: {
        totals: Record<'accrued' | 'approved' | 'paid', string>;
        lines: Array<{ id: string; order_no: string; status: 'accrued' | 'approved' | 'paid'; rate: string; basis: string; amount: string; accrued_at: string }>;
        payouts: Array<{ payout_no: string; from: string; to: string; amount: string; paid_at: string | null }>;
    };
    monthly: Array<{ month: string; orders: number; patients: number }>;
    counts: StageCounts;
    currency: string;
}

const TONE = { accrued: 'warning', approved: 'accent', paid: 'success' } as const;

/** Read-only referral and commission summary: what the lab owes (accrued, approved) and what it has paid. Money is the lab's figure; nothing here can be edited. */
export default function DoctorCommissions({ summary, monthly, counts, currency }: Props) {
    const { t } = useI18n();
    const money = (v: string) => formatMoney(v, currency);
    return (
        <DoctorShell title={t('dp.nav.commissions')} active="commissions">
            <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('dp.comm.title')}</h1>
            <p className="mt-1 text-[14px] text-ink-3">{t('dp.comm.subtitle', { orders: counts.total, patients: counts.patients })}</p>

            <div className="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-3" data-testid="comm-totals">
                {(['accrued', 'approved', 'paid'] as const).map((k) => (
                    <Card key={k} className="p-4"><p className="text-[13px] text-ink-3">{t(`dp.comm.${k}` as MessageKey)}</p><p className="mt-1 text-[22px] leading-7 font-semibold text-ink"><span className="ltr-iso" data-testid={`comm-${k}`}>{money(summary.totals[k])}</span></p></Card>
                ))}
            </div>

            <h2 className="mt-8 mb-3 text-[17px] font-semibold text-ink">{t('dp.monthly')}</h2>
            <Card className="p-4"><ul className="grid gap-2 sm:grid-cols-2">{monthly.map((m) => <li key={m.month} className="flex justify-between text-[13px]"><span className="ltr-iso text-ink-3">{m.month}</span><span className="text-ink-2">{t('dp.monthly.row', { orders: m.orders, patients: m.patients })}</span></li>)}</ul></Card>

            <h2 className="mt-8 mb-3 text-[17px] font-semibold text-ink">{t('dp.comm.lines')}</h2>
            {summary.lines.length === 0 ? <Card><EmptyState icon={Banknote} title={t('dp.comm.none')} description={t('dp.comm.noneHint')} /></Card> : (
                <ul className="flex flex-col gap-2" data-testid="comm-lines">
                    {summary.lines.map((l) => (
                        <li key={l.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-xl bg-surface px-4 py-3 text-[14px] shadow-sm">
                            <span className="min-w-0 flex-1"><span className="ltr-iso font-medium">{l.order_no}</span> <span className="text-ink-3">{formatDate(l.accrued_at)} · {l.rate}</span></span>
                            <span className="ltr-iso font-medium">{money(l.amount)}</span><Badge tone={TONE[l.status]}>{t(`dp.comm.${l.status}` as MessageKey)}</Badge>
                        </li>
                    ))}
                </ul>
            )}

            {summary.payouts.length > 0 ? (
                <>
                    <h2 className="mt-8 mb-3 text-[17px] font-semibold text-ink">{t('dp.comm.payouts')}</h2>
                    <ul className="flex flex-col gap-2">{summary.payouts.map((p) => <li key={p.payout_no} className="flex justify-between gap-3 rounded-xl bg-surface px-4 py-3 text-[14px] shadow-sm"><span><span className="ltr-iso font-medium">{p.payout_no}</span> <span className="text-ink-3">{formatDate(p.from)} - {formatDate(p.to)}</span></span><span className="ltr-iso">{money(p.amount)}</span></li>)}</ul>
                </>
            ) : null}
            <p className="mt-6 text-[12px] text-ink-3">{t('dp.comm.note')}</p>
        </DoctorShell>
    );
}
