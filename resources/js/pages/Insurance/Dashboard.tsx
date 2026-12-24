import { Link } from '@inertiajs/react';
import { AlertTriangle, ShieldCheck } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { EmptyState, Stat } from '@/components/ui';
import { Day, Money, Rows, Section, type Col } from '@/components/insurance/kit';
import { amount, CLAIM_STAGES, type ClaimStage } from '@/lib/insurance';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface AgingRow { insurer_id: string; insurer: string; buckets: Record<string, string>; total: string; claims: number }
interface Alerts {
    claims_to_file: Array<{ id: string; claim_no: string; insurer: string; submit_by: string; amount: string; overdue: boolean }>;
    preauth_expiring: Array<{ id: string; preauth_no: string; valid_until: string; approved_amount: string | null; patient: string }>;
    overdue_payment: Array<{ id: string; claim_no: string; insurer: string; amount: string; due_date: string }>;
    days: number;
}
interface Dash { funnel: Array<{ key: ClaimStage; count: number; amount: string }>; aging: AgingRow[]; outstanding_total: string; alerts: Alerts }
interface AlertRow { id: string; href: string | null; no: string; who: string; what: string; day: string; money: string | null; late: boolean }

const BUCKETS = ['0-30', '31-60', '61-90', '90+'];

export default function Dashboard({ dashboard: d }: { dashboard: Dash }) {
    const { t } = useI18n();
    const { canAny } = usePermission();
    const preauths = canAny(['insurance.preauth', 'insurance.view']);
    const alerts: AlertRow[] = [
        ...d.alerts.claims_to_file.map((a) => ({ id: `f${a.id}`, href: `/insurance/claims/${a.id}`, no: a.claim_no, who: a.insurer, what: a.overdue ? t('ins.alert.late') : t('ins.alert.fileBy'), day: a.submit_by, money: a.amount, late: a.overdue })),
        ...d.alerts.overdue_payment.map((a) => ({ id: `p${a.id}`, href: `/insurance/claims/${a.id}`, no: a.claim_no, who: a.insurer, what: t('ins.alert.unpaid'), day: a.due_date, money: a.amount, late: true })),
        ...d.alerts.preauth_expiring.map((a) => ({ id: `a${a.id}`, href: preauths ? `/insurance/preauths?q=${encodeURIComponent(a.preauth_no)}` : null, no: a.preauth_no, who: a.patient, what: t('ins.alert.preExpires'), day: a.valid_until, money: a.approved_amount, late: false })),
    ];
    const aging: Col<AgingRow>[] = [
        { key: 'insurer', header: t('ins.insurer'), primary: true, cell: (r) => r.insurer },
        ...BUCKETS.map((b) => ({ key: b, header: t('ins.days', { b }), end: true, cell: (r: AgingRow) => <Money v={r.buckets[b]} /> })),
        { key: 'total', header: t('ins.total.amount'), end: true, cell: (r) => <Money v={r.total} strong /> },
    ];

    return (
        <AppLayout title={t('ins.dash.title')}>
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {d.funnel.filter((f) => f.key !== 'paid').map((f) => (
                    <Stat key={f.key} label={t(`ins.funnel.${f.key}` as MessageKey)} value={f.count} hint={<bdi dir="ltr">PKR {amount(f.amount)}</bdi>} href={`/insurance/claims?status=${CLAIM_STAGES[f.key]}`} />
                ))}
            </div>

            {alerts.length > 0 ? (
                <Section title={`${t('ins.dash.alerts')} (${alerts.length})`}>
                    <ul className="divide-y divide-line">
                        {alerts.map((a) => {
                            const row = (
                                <>
                                    <AlertTriangle className={a.late ? 'size-4 shrink-0 text-danger' : 'size-4 shrink-0 text-warning'} aria-hidden />
                                    <span className="min-w-0 flex-1"><bdi dir="ltr" className="font-medium text-ink">{a.no}</bdi> <span className="text-ink-2">· {a.who} · {a.what} <Day v={a.day} /></span></span>
                                    {a.money ? <Money v={a.money} /> : null}
                                </>
                            );
                            const cls = 'flex items-center gap-3 px-4 py-2.5 text-[13px] sm:px-6';
                            return <li key={a.id}>{a.href ? <Link href={a.href} className={`${cls} hover:bg-hover`}>{row}</Link> : <div className={cls}>{row}</div>}</li>;
                        })}
                    </ul>
                </Section>
            ) : null}

            <Section title={t('ins.dash.aging')} action={d.aging.length > 0 ? <span className="text-[13px] text-ink-2">{t('ins.total.amount')} <Money v={d.outstanding_total} strong /></span> : undefined}>
                {d.aging.length === 0 ? <EmptyState icon={ShieldCheck} title={t('ins.dash.noAging')} description={t('ins.dash.noAgingHint')} /> : <Rows cols={aging} rows={d.aging} rowKey={(r) => r.insurer_id} label={t('ins.dash.aging')} />}
            </Section>
        </AppLayout>
    );
}
