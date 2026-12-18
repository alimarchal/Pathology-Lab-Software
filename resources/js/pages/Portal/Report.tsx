import { useState } from 'react';
import { Link } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, CheckCircle2, Download, Printer, Share2 } from 'lucide-react';
import { Badge } from '@/components/ui';
import { PortalShell } from '@/components/lab/PortalShell';
import { Sparkline } from '@/components/portal/Sparkline';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';

interface Row {
    type: 'heading' | 'param';
    text?: string;
    name?: string;
    value?: string;
    unit?: string;
    ref?: string;
    flag?: string;
    numeric?: number | null;
    prev?: { value: string; date: string } | null;
    history?: Array<{ value: string; numeric: number | null; date: string }>;
    meaning?: { en: string; ur: string } | null;
}
interface Props {
    report: { id: string; report_no: string; version: number; status: string; released_at: string | null; pdf: string };
    sections: Array<{ title: string; rows: Row[]; text_only: boolean }>;
    smart: boolean;
    current: { id: string; report_no: string } | null;
    lab: { name: string; phone: string | null } | null;
    order: { order_no: string; registered_at: string; reported_at: string } | null;
}

const KNOWN = ['normal', 'low', 'high', 'critical_low', 'critical_high', 'abnormal', 'borderline'];
const TONE: Record<string, 'success' | 'warning' | 'danger' | 'neutral'> = { normal: 'success', low: 'warning', high: 'warning', abnormal: 'warning', borderline: 'warning', critical_low: 'danger', critical_high: 'danger' };

/** One released report read on screen: flag as a word (never colour alone), before-value, trend, critical callout, optional plain-language note. */
export default function PortalReport({ report, sections, smart, current, lab, order }: Props) {
    const { t, locale } = useI18n();
    const [copied, setCopied] = useState(false);
    const params = sections.flatMap((s) => s.rows).filter((r) => r.type === 'param');
    const outside = params.filter((r) => r.flag && r.flag !== 'normal').length;

    const share = async () => {
        const url = window.location.href;
        try {
            if (navigator.share) await navigator.share({ title: t('pt.rep.title', { no: report.report_no }), url });
            else { await navigator.clipboard.writeText(url); setCopied(true); window.setTimeout(() => setCopied(false), 2500); }
        } catch { /* the patient closed the share sheet */ }
    };
    const btn = 'inline-flex h-11 items-center justify-center gap-2 rounded-[10px] px-4 text-[15px] font-medium';

    return (
        <PortalShell title={t('pt.rep.title', { no: report.report_no })} logout width="max-w-[720px]">
            <Link href="/portal" className="inline-flex h-11 items-center gap-1.5 text-[15px] font-medium text-accent print:hidden"><ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('pt.rep.back')}</Link>
            <h1 className="mt-1 text-[24px] leading-8 font-semibold tracking-tight text-ink"><span className="ltr-iso">{report.report_no}</span></h1>
            <p className="mt-1 text-[14px] text-ink-3">{lab?.name ? `${lab.name} · ` : ''}{t('pt.rep.date', { date: formatDate(report.released_at) })}</p>

            <div className="mt-4 grid grid-cols-1 gap-2 min-[400px]:grid-cols-3 print:hidden">
                <a href={report.pdf} className={`${btn} bg-accent-solid text-white`} data-testid="portal-report-pdf"><Download className="size-4" aria-hidden />{t('pt.rep.pdf')}</a>
                <button type="button" onClick={share} className={`${btn} bg-surface text-ink shadow-sm hover:bg-hover`} data-testid="portal-report-share"><Share2 className="size-4" aria-hidden />{copied ? t('pt.rep.shared') : t('pt.rep.share')}</button>
                <button type="button" onClick={() => window.print()} className={`${btn} bg-surface text-ink shadow-sm hover:bg-hover`} data-testid="portal-report-print"><Printer className="size-4" aria-hidden />{t('pt.rep.print')}</button>
            </div>

            {report.status !== 'final' ? (
                <div className="mt-6 rounded-2xl bg-warning-soft p-4 text-[15px] leading-6 text-ink" role="status">
                    <p>{t('pt.rep.superseded')}</p>
                    {current ? <Link href={`/portal/reports/${current.id}`} className="mt-2 inline-flex h-11 items-center font-medium text-accent">{t('pt.rep.openCurrent')} <span className="ltr-iso ms-1">{current.report_no}</span></Link> : null}
                </div>
            ) : sections.length === 0 ? (
                <p className="mt-6 rounded-2xl bg-surface p-4 text-[15px] text-ink-2 shadow-sm">{t('pt.rep.noRows')}</p>
            ) : (
                <>
                    <p className={`mt-6 flex items-center gap-2 rounded-2xl p-4 text-[15px] font-medium ${outside ? 'bg-warning-soft text-ink' : 'bg-success-soft text-ink'}`} role="status" data-testid="portal-summary">
                        {outside ? <AlertTriangle className="size-5 shrink-0 text-warning" aria-hidden /> : <CheckCircle2 className="size-5 shrink-0 text-success" aria-hidden />}
                        {outside ? t('pt.rep.attention', { n: outside }) : t('pt.rep.allClear')}
                    </p>
                    {sections.map((s, si) => (
                        <section key={si} className="mt-6" aria-labelledby={`sec-${si}`}>
                            <h2 id={`sec-${si}`} className="mb-2 text-[17px] font-semibold text-ink">{s.title}</h2>
                            {s.text_only ? <p className="rounded-2xl bg-surface p-4 text-[15px] text-ink-2 shadow-sm">{t('pt.rep.textOnly')}</p> : (
                                <ul className="flex flex-col gap-2">
                                    {s.rows.map((r, i) => r.type === 'heading' ? (
                                        <li key={i} className="mt-2 text-[13px] font-semibold tracking-wide text-ink-3 uppercase">{r.text}</li>
                                    ) : <ParamCard key={i} r={r} smart={smart} locale={locale} />)}
                                </ul>
                            )}
                        </section>
                    ))}
                </>
            )}
            <p className="mt-8 text-center text-[13px] leading-5 text-ink-3">{t('pt.rep.disclaimer')}{lab?.phone ? <> <span className="ltr-iso">{lab.phone}</span></> : null}</p>
            {order ? <p className="sr-only">{order.order_no}</p> : null}
        </PortalShell>
    );

    function ParamCard({ r, smart: withMeaning, locale: loc }: { r: Row; smart: boolean; locale: string }) {
        const flag = KNOWN.includes(r.flag ?? '') ? (r.flag as string) : (r.flag ? 'abnormal' : 'normal');
        const critical = flag.startsWith('critical');
        const series = [...(r.history ?? []).map((h) => h.numeric), r.numeric ?? null].filter((v): v is number => typeof v === 'number');
        const meaning = withMeaning && r.meaning ? (loc === 'ur' ? r.meaning.ur : r.meaning.en) : null;
        return (
            <li className={`rounded-2xl bg-surface p-4 shadow-sm ${critical ? 'ring-2 ring-danger' : ''}`} data-flag={flag} data-testid="portal-param">
                <div className="flex items-start justify-between gap-3">
                    <p className="min-w-0 text-[15px] font-semibold text-ink">{r.name}</p>
                    <Badge tone={TONE[flag] ?? 'neutral'}>{t(`pt.flag.${flag}` as MessageKey)}</Badge>
                </div>
                <p className="mt-1 flex flex-wrap items-baseline gap-x-2">
                    <span className="text-[26px] leading-9 font-semibold text-ink"><span className="ltr-iso">{r.value}</span></span>
                    {r.unit ? <span className="text-[14px] text-ink-3"><span className="ltr-iso">{r.unit}</span></span> : null}
                </p>
                <dl className="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-[14px]">
                    {r.ref ? <><dt className="text-ink-3">{t('pt.rep.range')}</dt><dd className="text-ink"><span className="ltr-iso">{r.ref}</span></dd></> : null}
                    {r.prev ? <><dt className="text-ink-3">{t('pt.rep.previous')}</dt><dd className="text-ink"><span className="ltr-iso">{r.prev.value}</span> <span className="text-ink-3">({r.prev.date})</span></dd></> : null}
                </dl>
                {series.length >= 2 ? <div className="mt-2 flex items-center gap-2 text-[13px] text-ink-3"><span>{t('pt.rep.trend')}</span><Sparkline values={series} flagged={flag !== 'normal'} /></div> : null}
                {critical ? <p className="mt-3 flex items-start gap-2 rounded-xl bg-danger-soft p-3 text-[14px] leading-5 text-ink" role="alert"><AlertTriangle className="mt-0.5 size-4 shrink-0 text-danger" aria-hidden />{t('pt.rep.critical')}</p> : null}
                {meaning ? <div className="mt-3 border-t border-line pt-3 text-[14px] leading-5 text-ink-2"><p className="font-medium text-ink">{t('pt.rep.mean')}</p><p className="mt-0.5">{meaning}</p><p className="mt-1 text-[12px] text-ink-3">{t('pt.rep.meanNote')}</p></div> : null}
            </li>
        );
    }
}
