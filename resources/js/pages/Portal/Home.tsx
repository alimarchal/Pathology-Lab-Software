import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronRight, Download, FileText, HelpCircle, KeyRound } from 'lucide-react';
import { Badge, Button, Card, EmptyState, Sheet } from '@/components/ui';
import { PortalShell } from '@/components/lab/PortalShell';
import { TrendsPanel } from '@/components/trends/TrendsPanel';
import { useI18n } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import type { MessageKey } from '@/lib/i18n';

interface Props {
    patient: { name: string; mrn: string };
    orders: Array<{ id: string; order_no: string; ordered_at: string | null; status: string }>;
    reports: Array<{ id: string; order_id: string; report_no: string; status: string; version: number; released_at: string | null }>;
    invoices?: Array<{ id: string; invoice_no: string; issued_at: string | null; status: string; total: string; paid: string; balance: string }>;
    dues?: string;
}

/** The patient's own released reports. Orders without a released report show as "in progress". */
export default function PortalHome({ patient, orders, reports, invoices = [], dues = '0.00' }: Props) {
    const { t } = useI18n();
    const [help, setHelp] = useState(false);
    const released = new Set(reports.map((r) => r.order_id));
    const pending = orders.filter((o) => !released.has(o.id) && o.status !== 'cancelled');
    return (
        <PortalShell title={t('portal.home.title')} logout width="max-w-[720px]">
            <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('portal.home.hello', { name: patient.name })}</h1>
            <p className="mt-1 text-[14px] text-ink-3">{t('portal.home.mrn')} <span className="ltr-iso">{patient.mrn}</span></p>
            <div className="mt-4 flex flex-wrap gap-2">
                <button type="button" onClick={() => setHelp(true)} className="inline-flex h-11 items-center gap-2 rounded-full bg-surface px-4 text-[15px] font-medium text-ink shadow-sm hover:bg-hover" data-testid="portal-help"><HelpCircle className="size-[18px]" aria-hidden />{t('pt.helpLink')}</button>
                <Link href="/portal/password" className="inline-flex h-11 items-center gap-2 rounded-full bg-surface px-4 text-[15px] font-medium text-ink shadow-sm hover:bg-hover" data-testid="portal-change-password"><KeyRound className="size-[18px]" aria-hidden />{t('pt.home.change')}</Link>
            </div>

            <h2 className="mt-8 text-[17px] font-semibold text-ink">{t('portal.home.reports')}</h2>
            {reports.length > 0 ? <p className="mt-1 mb-3 text-[14px] text-ink-3">{t('pt.home.tapHint')}</p> : <div className="mb-3" />}
            {reports.length === 0 ? (
                <Card><EmptyState icon={FileText} title={t('portal.home.none')} description={t('portal.home.noneHint')} /></Card>
            ) : (
                <ul className="flex flex-col gap-3" data-testid="portal-reports">
                    {reports.map((r) => (
                        <li key={r.id}>
                            <Card className="flex flex-wrap items-center gap-3 p-4">
                                <Link href={`/portal/reports/${r.id}`} className="flex min-h-12 min-w-0 flex-1 items-center gap-3" data-testid="portal-view">
                                    <div className="grid size-11 shrink-0 place-items-center rounded-xl bg-accent-soft text-accent"><FileText className="size-5" aria-hidden /></div>
                                    <div className="min-w-0 flex-1">
                                        <p className="font-semibold text-ink"><span className="ltr-iso">{r.report_no}</span></p>
                                        <p className="text-[13px] text-ink-3">{formatDate(r.released_at)}{r.version > 1 ? ` · ${t('portal.home.amended', { n: r.version })}` : ''}</p>
                                    </div>
                                    {r.status === 'superseded' ? <Badge tone="neutral">{t('portal.home.superseded')}</Badge> : null}
                                    <span className="inline-flex items-center gap-1 text-[15px] font-medium text-accent">{t('pt.home.view')}<ChevronRight className="size-4 rtl:rotate-180" aria-hidden /></span>
                                </Link>
                                <a href={`/portal/reports/${r.id}/pdf`} className="inline-flex h-11 w-full items-center justify-center gap-2 rounded-[10px] bg-accent-solid px-4 text-[15px] font-medium text-white sm:w-auto" data-testid="portal-download">
                                    <Download className="size-4" aria-hidden />{t('portal.home.download')}
                                </a>
                            </Card>
                        </li>
                    ))}
                </ul>
            )}

            {reports.length > 0 ? <div className="mt-8"><TrendsPanel base="/portal/trends" testId="portal-trends" /></div> : null}

            {invoices.length > 0 ? (
                <>
                    <h2 className="mt-8 mb-3 text-[17px] font-semibold text-ink">{t('pt.home.invoices')}{Number(dues) > 0 ? <span className="ms-2 text-[14px] font-normal text-ink-3">{t('pt.home.due')} <span className="ltr-iso">{dues}</span></span> : null}</h2>
                    <ul className="flex flex-col gap-2" data-testid="portal-invoices">
                        {invoices.map((i) => (
                            <li key={i.id} className="flex items-center justify-between rounded-xl bg-surface px-4 py-3 text-[14px] shadow-sm">
                                <span><span className="ltr-iso font-medium">{i.invoice_no}</span> <span className="text-ink-3">{formatDate(i.issued_at)}</span></span>
                                <span className="flex items-center gap-3"><span className="ltr-iso">{i.total}</span><Badge tone={i.status === 'paid' ? 'success' : 'warning'}>{i.status === 'paid' ? t('pt.home.paid') : t('pt.home.owing', { amount: i.balance })}</Badge></span>
                            </li>
                        ))}
                    </ul>
                </>
            ) : null}

            {pending.length > 0 ? (
                <>
                    <h2 className="mt-8 mb-3 text-[17px] font-semibold text-ink">{t('portal.home.inProgress')}</h2>
                    <ul className="flex flex-col gap-2">
                        {pending.map((o) => <li key={o.id} className="flex items-center justify-between rounded-xl bg-surface px-4 py-3 text-[14px] shadow-sm"><span><span className="ltr-iso font-medium">{o.order_no}</span> <span className="text-ink-3">{formatDate(o.ordered_at)}</span></span><Badge tone="warning">{t('portal.home.preparing')}</Badge></li>)}
                    </ul>
                </>
            ) : null}
            <Sheet open={help} onClose={() => setHelp(false)} title={t('pt.faq.title')} placement="center">
                <div className="flex flex-col gap-4">
                    {[1, 2, 3, 4].map((n) => (
                        <div key={n}>
                            <h3 className="text-[16px] font-semibold text-ink">{t(`pt.faq.q${n}` as MessageKey)}</h3>
                            <p className="mt-1 text-[15px] leading-6 text-ink-2">{t(`pt.faq.a${n}` as MessageKey)}</p>
                        </div>
                    ))}
                    <Button variant="secondary" size="lg" className="h-12 text-base" onClick={() => setHelp(false)}>{t('pt.faq.close')}</Button>
                </div>
            </Sheet>
        </PortalShell>
    );
}
