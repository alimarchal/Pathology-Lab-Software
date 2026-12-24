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

const row = 'flex min-h-12 w-full items-center gap-3 px-4 text-start hover:bg-hover sm:px-5';

/** The patient's own released reports. Orders without a released report show as "being prepared" in the same list. */
export default function PortalHome({ patient, orders, reports, invoices = [], dues = '0.00' }: Props) {
    const { t } = useI18n();
    const [help, setHelp] = useState(false);
    const released = new Set(reports.map((r) => r.order_id));
    const pending = orders.filter((o) => !released.has(o.id) && o.status !== 'cancelled');
    return (
        <PortalShell title={t('portal.home.title')} logout width="max-w-[720px]">
            <h1 className="text-[24px] leading-8 font-bold tracking-tight text-ink">{t('portal.home.title')}</h1>
            <p className="mt-1 text-[14px] text-ink-3">{patient.name} · <span className="ltr-iso">{patient.mrn}</span></p>

            <Card className="mt-5 overflow-hidden">
                {reports.length === 0 && pending.length === 0 ? <EmptyState icon={FileText} title={t('portal.home.none')} description={t('portal.home.noneHint')} /> : (
                    <ul className="divide-y divide-line" data-testid="portal-reports">
                        {reports.map((r) => (
                            <li key={r.id} className="flex items-center gap-1 pe-2">
                                <Link href={`/portal/reports/${r.id}`} className="flex min-h-16 min-w-0 flex-1 items-center gap-3 py-3 ps-4 hover:bg-hover sm:ps-5" data-testid="portal-view">
                                    <span className="min-w-0 flex-1">
                                        <span className="block text-[16px] font-semibold text-ink">{formatDate(r.released_at)}</span>
                                        <span className="block text-[13px] text-ink-3"><span className="ltr-iso">{r.report_no}</span>{r.version > 1 ? ` · ${t('portal.home.amended', { n: r.version })}` : ''}</span>
                                    </span>
                                    {r.status === 'superseded' ? <Badge>{t('portal.home.superseded')}</Badge> : null}
                                    <span className="inline-flex items-center gap-1 text-[15px] font-medium text-accent">{t('pt.home.open')}<ChevronRight className="size-4 rtl:rotate-180" aria-hidden /></span>
                                </Link>
                                <a href={`/portal/reports/${r.id}/pdf`} aria-label={`${t('portal.home.download')} ${r.report_no}`} title={t('portal.home.download')} className="grid size-11 shrink-0 place-items-center rounded-full text-ink-2 hover:bg-hover hover:text-ink" data-testid="portal-download">
                                    <Download className="size-5" aria-hidden />
                                </a>
                            </li>
                        ))}
                        {pending.map((o) => (
                            <li key={o.id} className="flex min-h-16 items-center gap-3 px-4 py-3 sm:px-5" data-testid="portal-pending">
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[16px] font-semibold text-ink">{formatDate(o.ordered_at)}</span>
                                    <span className="ltr-iso block text-[13px] text-ink-3">{o.order_no}</span>
                                </span>
                                <Badge tone="warning">{t('portal.home.preparing')}</Badge>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>

            {reports.length > 0 ? <div className="mt-6"><TrendsPanel base="/portal/trends" testId="portal-trends" /></div> : null}

            {invoices.length > 0 ? (
                <section className="mt-6" aria-labelledby="inv-h">
                    <div className="mb-2 flex items-end justify-between gap-3 px-1">
                        <h2 id="inv-h" className="text-[15px] font-semibold text-ink">{t('pt.home.invoices')}</h2>
                        {Number(dues) > 0 ? <p className="text-[14px] text-ink-2">{t('pt.home.due')} <span className="ltr-iso font-semibold text-ink">{dues}</span></p> : null}
                    </div>
                    <Card className="overflow-hidden">
                        <ul className="divide-y divide-line" data-testid="portal-invoices">
                            {invoices.map((i) => (
                                <li key={i.id} className="flex items-center justify-between gap-3 px-4 py-3 text-[14px] sm:px-5">
                                    <span className="min-w-0"><span className="block text-ink">{formatDate(i.issued_at)}</span><span className="ltr-iso block text-[13px] text-ink-3">{i.invoice_no}</span></span>
                                    <span className="flex items-center gap-3"><span className="ltr-iso tabular-nums">{i.total}</span><Badge tone={i.status === 'paid' ? 'success' : 'warning'}>{i.status === 'paid' ? t('pt.home.paid') : t('pt.home.owing', { amount: i.balance })}</Badge></span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                </section>
            ) : null}

            <Card className="mt-6 divide-y divide-line overflow-hidden text-[15px] font-medium text-ink">
                <button type="button" onClick={() => setHelp(true)} className={row} data-testid="portal-help"><HelpCircle className="size-5 text-ink-3" aria-hidden /><span className="flex-1">{t('pt.helpLink')}</span><ChevronRight className="size-4 text-ink-3 rtl:rotate-180" aria-hidden /></button>
                <Link href="/portal/password" className={row} data-testid="portal-change-password"><KeyRound className="size-5 text-ink-3" aria-hidden /><span className="flex-1">{t('pt.home.change')}</span><ChevronRight className="size-4 text-ink-3 rtl:rotate-180" aria-hidden /></Link>
            </Card>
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
