import { useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { Download, Eye, FileText, HelpCircle, KeyRound, Search } from 'lucide-react';
import { Badge, Button, Card, EmptyState, Sheet, controlClass } from '@/components/ui';
import { PortalShell } from '@/components/lab/PortalShell';
import { TrendsPanel } from '@/components/trends/TrendsPanel';
import { useI18n } from '@/lib/i18n';
import { formatDate, formatMoney } from '@/lib/format';
import { cn } from '@/lib/cn';
import type { MessageKey } from '@/lib/i18n';

interface Report { id: string; order_id: string; order_no: string | null; report_no: string; label: string | null; status: string; version: number; visited_at: string | null; released_at: string | null }
interface Props {
    patient: { name: string; mrn: string };
    lab?: string;
    orders: Array<{ id: string; order_no: string; ordered_at: string | null; status: string }>;
    reports: Report[];
    invoices?: Array<{ id: string; invoice_no: string; issued_at: string | null; status: string; total: string; paid: string; balance: string }>;
    dues?: string;
}
type Row = { key: string; date: string | null; title: string; no: string; report: Report | null };

/** Searching is worth a box only when the list is longer than one look. */
const SEARCH_FROM = 6;
const th = 'px-5 py-2.5 text-start text-[12.5px] font-medium text-ink-3';
const action = 'inline-flex h-10 items-center gap-1.5 rounded-lg px-3 text-[14px] font-medium transition';

/** The patient's own released reports as one plain list, latest visit first. An order without a released report shows as "being prepared" in its place. */
export default function PortalHome({ patient, lab, orders, reports, invoices = [], dues = '0.00' }: Props) {
    const { t } = useI18n();
    const [help, setHelp] = useState(false);
    const [q, setQ] = useState('');

    const rows = useMemo<Row[]>(() => {
        const released = new Set(reports.map((r) => r.order_id));
        const waiting = orders.filter((o) => !released.has(o.id) && o.status !== 'cancelled').map((o) => ({ key: o.id, date: o.ordered_at, title: t('pt.home.waiting'), no: o.order_no, report: null }));
        const done = reports.map((r) => ({ key: r.id, date: r.visited_at ?? r.released_at, title: r.label?.trim() || t('pt.home.report'), no: r.report_no, report: r }));
        return [...waiting, ...done].sort((a, b) => (b.date ?? '').localeCompare(a.date ?? ''));
    }, [orders, reports, t]);
    const needle = q.trim().toLowerCase();
    const shown = needle === '' ? rows : rows.filter((r) => `${r.title} ${r.no} ${formatDate(r.date)}`.toLowerCase().includes(needle));
    const latest = rows.find((r) => r.report !== null)?.report?.order_id;

    return (
        <PortalShell title={t('portal.home.title')} brand={lab} logout width="max-w-[1080px]">
            <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
                <div className="min-w-0">
                    <h1 className="text-[26px] leading-9 font-bold tracking-tight text-ink">{t('portal.home.title')}</h1>
                    <p className="mt-0.5 text-[14px] text-ink-3">{patient.name} · <span className="ltr-iso">{patient.mrn}</span></p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="ghost" icon={<HelpCircle className="size-4" aria-hidden />} onClick={() => setHelp(true)} data-testid="portal-help">{t('pt.helpLink')}</Button>
                    <Link href="/portal/password" className={cn(action, 'text-ink-2 hover:bg-hover')} data-testid="portal-change-password"><KeyRound className="size-4" aria-hidden />{t('pt.home.change')}</Link>
                </div>
            </div>

            <Card className="mt-5 overflow-hidden p-0">
                {rows.length > SEARCH_FROM ? (
                    <div className="relative border-b border-line p-3 sm:px-5">
                        <Search className="pointer-events-none absolute top-1/2 size-4 -translate-y-1/2 text-ink-3 ltr:left-6 rtl:right-6 sm:ltr:left-8 sm:rtl:right-8" aria-hidden />
                        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} aria-label={t('pt.home.search')} placeholder={t('pt.home.search')} className={cn(controlClass, 'w-full ps-9 sm:max-w-sm')} data-testid="portal-search" />
                    </div>
                ) : null}
                {rows.length === 0 ? <EmptyState icon={FileText} title={t('portal.home.none')} description={t('portal.home.noneHint')} /> : shown.length === 0 ? <p className="px-5 py-10 text-center text-[14px] text-ink-3">{t('pt.home.noMatch')}</p> : (
                    <table className="w-full" data-testid="portal-reports">
                        <thead className="border-b border-line bg-surface-2/60 max-md:sr-only">
                            <tr><th scope="col" className={cn(th, 'w-40')}>{t('pt.home.date')}</th><th scope="col" className={th}>{t('pt.home.test')}</th><th scope="col" className={cn(th, 'w-60')}>{t('pt.home.no')}</th><th scope="col" className={cn(th, 'w-56 text-end')}><span className="sr-only">{t('pt.home.open')}</span></th></tr>
                        </thead>
                        <tbody className="divide-y divide-line">
                            {shown.map(({ key, date, title, no, report }) => (
                                <tr key={key} className="transition hover:bg-hover max-md:grid max-md:grid-cols-[1fr_auto] max-md:items-center max-md:gap-x-3 max-md:px-4 max-md:py-3" data-testid={report ? 'portal-report' : 'portal-pending'}>
                                    <td className="text-[14px] whitespace-nowrap text-ink-2 max-md:order-2 max-md:col-start-1 max-md:text-[13px] max-md:text-ink-3 md:px-5 md:py-3.5">{formatDate(date)}</td>
                                    <td className="min-w-0 max-md:order-1 max-md:col-span-2 md:px-5 md:py-3.5">
                                        <span className="text-[15px] font-medium text-ink">{title}</span>
                                        {report && report.order_id === latest ? <span className="ms-2"><Badge tone="accent">{t('pt.home.latest')}</Badge></span> : null}
                                        {report && report.version > 1 ? <span className="ms-2 text-[13px] text-ink-3">{t('portal.home.amended', { n: report.version })}</span> : null}
                                        {report?.status === 'superseded' ? <span className="ms-2"><Badge>{t('portal.home.superseded')}</Badge></span> : null}
                                    </td>
                                    <td className="ltr-iso text-[13px] text-ink-3 max-md:hidden md:px-5 md:py-3.5">{no}</td>
                                    <td className="text-end whitespace-nowrap max-md:order-3 md:px-3 md:py-2">
                                        {report ? (
                                            <span className="inline-flex items-center gap-1">
                                                <Link href={`/portal/reports/${report.id}`} className={cn(action, 'text-accent hover:bg-accent-soft')} data-testid="portal-view"><Eye className="size-4" aria-hidden />{t('pt.home.open')}</Link>
                                                <a href={`/portal/reports/${report.id}/pdf`} aria-label={`${t('portal.home.download')} ${report.report_no}`} title={t('portal.home.download')} className={cn(action, 'text-ink-2 hover:bg-active')} data-testid="portal-download"><Download className="size-4" aria-hidden />PDF</a>
                                            </span>
                                        ) : <span className="md:pe-2"><Badge tone="warning">{t('portal.home.preparing')}</Badge></span>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </Card>

            {reports.length > 0 ? <div className="mt-6"><TrendsPanel base="/portal/trends" testId="portal-trends" /></div> : null}

            {invoices.length > 0 ? (
                <section className="mt-6" aria-labelledby="inv-h">
                    <div className="mb-2 flex items-end justify-between gap-3 px-1">
                        <h2 id="inv-h" className="text-[15px] font-semibold text-ink">{t('pt.home.invoices')}</h2>
                        {Number(dues) > 0 ? <p className="text-[14px] text-ink-2">{t('pt.home.due')} <span className="ltr-iso font-semibold text-ink">{formatMoney(dues)}</span></p> : null}
                    </div>
                    <Card className="overflow-hidden p-0">
                        <ul className="divide-y divide-line" data-testid="portal-invoices">
                            {invoices.map((i) => (
                                <li key={i.id} className="flex items-center gap-4 px-4 py-3 text-[14px] sm:px-5">
                                    <span className="w-28 shrink-0 text-ink-2">{formatDate(i.issued_at)}</span>
                                    <span className="ltr-iso min-w-0 flex-1 truncate text-[13px] text-ink-3">{i.invoice_no}</span>
                                    <span className="ltr-iso tabular-nums text-ink">{formatMoney(i.total)}</span>
                                    <Badge tone={i.status === 'paid' ? 'success' : 'warning'}>{i.status === 'paid' ? t('pt.home.paid') : t('pt.home.owing', { amount: i.balance })}</Badge>
                                </li>
                            ))}
                        </ul>
                    </Card>
                </section>
            ) : null}

            <Sheet open={help} onClose={() => setHelp(false)} title={t('pt.faq.title')}>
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
