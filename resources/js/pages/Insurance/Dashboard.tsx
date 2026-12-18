import { Link } from '@inertiajs/react';
import { AlertTriangle, ShieldCheck } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { EmptyState } from '@/components/ui';
import { Day, Money, Rows, Section, Stat, type Col } from '@/components/insurance/kit';
import { amount } from '@/lib/insurance';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface AgingRow { insurer_id: string; insurer: string; buckets: Record<string, string>; total: string; claims: number }
interface Alerts {
    claims_to_file: Array<{ id: string; claim_no: string; insurer: string; submit_by: string; amount: string; overdue: boolean }>;
    preauth_expiring: Array<{ id: string; preauth_no: string; valid_until: string; approved_amount: string | null; patient: string }>;
    overdue_payment: Array<{ id: string; claim_no: string; insurer: string; amount: string; due_date: string }>;
    days: number;
}
interface Dash { funnel: Array<{ key: string; count: number; amount: string }>; aging: AgingRow[]; outstanding_total: string; alerts: Alerts }

const BUCKETS = ['0-30', '31-60', '61-90', '90+'];

export default function Dashboard({ dashboard: d }: { dashboard: Dash }) {
    const { t } = useI18n();
    const max = Math.max(1, ...d.funnel.map((f) => f.count));
    const aging: Col<AgingRow>[] = [
        { key: 'insurer', header: t('ins.insurer'), primary: true, cell: (r) => r.insurer },
        ...BUCKETS.map((b) => ({ key: b, header: t('ins.days', { b }), end: true, cell: (r: AgingRow) => <Money v={r.buckets[b]} /> })),
        { key: 'total', header: t('ins.total.amount'), end: true, cell: (r) => <Money v={r.total} strong /> },
    ];
    const alertCount = d.alerts.claims_to_file.length + d.alerts.preauth_expiring.length + d.alerts.overdue_payment.length;

    return (
        <AppLayout title={t('ins.dash.title')}>
            <div className="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Stat label={t('ins.dash.receivable')} value={<Money v={d.outstanding_total} />} hint={t('ins.dash.receivableHint')} />
                {d.funnel.filter((f) => ['ready', 'sent', 'decided'].includes(f.key)).map((f) => <Stat key={f.key} label={t(`ins.funnel.${f.key}` as MessageKey)} value={f.count} hint={`PKR ${f.amount}`} />)}
            </div>

            <Section title={t('ins.dash.funnel')}>
                <ol className="space-y-2" aria-label={t('ins.dash.funnel')}>
                    {d.funnel.map((f) => (
                        <li key={f.key} className="grid grid-cols-[6.5rem_1fr_auto] items-center gap-3 text-[13px] sm:grid-cols-[13rem_1fr_9rem]">
                            <Link href={`/insurance/claims?status=${statusesFor(f.key)}`} className="text-ink-2 hover:underline">{t(`ins.funnel.${f.key}` as MessageKey)}</Link>
                            <span className="h-3 overflow-hidden rounded-full bg-active" aria-hidden><span className="block h-full rounded-full bg-accent-solid" style={{ width: `${Math.max(2, (f.count / max) * 100)}%` }} /></span>
                            <span className="text-end tabular-nums"><bdi dir="ltr">{f.count} · {amount(f.amount)}</bdi></span>
                        </li>
                    ))}
                </ol>
            </Section>

            <Section title={t('ins.dash.aging')}>
                {d.aging.length === 0 ? <EmptyState icon={ShieldCheck} title={t('ins.dash.noAging')} description={t('ins.dash.noAgingHint')} /> : <Rows cols={aging} rows={d.aging} rowKey={(r) => r.insurer_id} label={t('ins.dash.aging')} />}
            </Section>

            <Section title={`${t('ins.dash.alerts')}${alertCount ? ` (${alertCount})` : ''}`}>
                {alertCount === 0 ? <p className="text-[14px] text-ink-3">{t('ins.dash.noAlerts')}</p> : (
                    <ul className="space-y-2 text-[14px]">
                        {d.alerts.claims_to_file.map((a) => (
                            <li key={a.id} className="flex items-start gap-2"><AlertTriangle className={a.overdue ? 'size-4 shrink-0 text-danger' : 'size-4 shrink-0 text-warning'} aria-hidden />
                                <span><Link className="font-medium hover:underline" href={`/insurance/claims/${a.id}`}>{a.claim_no}</Link> · {a.insurer} · {a.overdue ? t('ins.alert.late') : t('ins.alert.fileBy')} <Day v={a.submit_by} /> · <Money v={a.amount} /></span></li>
                        ))}
                        {d.alerts.preauth_expiring.map((a) => (
                            <li key={a.id} className="flex items-start gap-2"><AlertTriangle className="size-4 shrink-0 text-warning" aria-hidden /><span>{a.preauth_no} · {a.patient} · {t('ins.alert.preExpires')} <Day v={a.valid_until} /></span></li>
                        ))}
                        {d.alerts.overdue_payment.map((a) => (
                            <li key={a.id} className="flex items-start gap-2"><AlertTriangle className="size-4 shrink-0 text-warning" aria-hidden />
                                <span><Link className="font-medium hover:underline" href={`/insurance/claims/${a.id}`}>{a.claim_no}</Link> · {a.insurer} · {t('ins.alert.unpaid')} <Day v={a.due_date} /> · <Money v={a.amount} /></span></li>
                        ))}
                    </ul>
                )}
            </Section>
        </AppLayout>
    );
}

function statusesFor(key: string): string {
    return ({ draft: 'draft', ready: 'ready', sent: 'submitted,acknowledged,under_review,resubmitted,appealed', decided: 'approved,partially_approved,rejected', paid: 'partially_paid,paid,closed' } as Record<string, string>)[key] ?? '';
}
