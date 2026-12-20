import { router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, MapPin, Phone, Truck, Check } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { AptStatusBadge, AptTabs } from '@/components/appointments/AptBits';
import { Badge, Button, Card, EmptyState, Select, useToast } from '@/components/ui';
import { DateField } from '@/components/form';
import { PrintButton, PrintFooter, PrintHeader } from '@/components/print';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { useMoney } from '@/lib/counter';
import { dayLabel, shiftDay, today, useAptRefresh } from '@/lib/appointments';
import { usePermission } from '@/lib/permissions';
import type { AptResource, RouteStop } from '@/types/appointments';

interface Props {
    date: string;
    rows: RouteStop[];
    resources: AptResource[];
    resource_id: string | null;
}

/** Phlebotomist route sheet. On screen: tap-friendly cards (phone). Printed: one dense A4 table with a signature column. */
export default function RouteSheet({ date, rows, resources, resource_id }: Props) {
    const { t } = useI18n();
    const money = useMoney();
    const toast = useToast();
    const { can } = usePermission();
    useAptRefresh(['rows']);
    const routes = resources.filter((r) => r.kind === 'route');
    const go = (q: { date?: string; resource_id?: string | null }) => router.get('/appointments/route-sheet', { date, ...(resource_id ? { resource_id } : {}), ...q, ...(q.resource_id === '' ? { resource_id: undefined } : {}) }, { preserveScroll: true });
    const total = rows.reduce((s, r) => s + Number(r.to_collect), 0);

    const step = async (r: RouteStop, to: 'dispatch' | 'collect') => {
        try {
            await api.post(`/appointments/${r.id}/${to}`, {});
            toast.success(t('apt.toast.updated'));
            router.reload({ only: ['rows'], preserveScroll: true } as Parameters<typeof router.reload>[0]);
        } catch (e) {
            toast.error(e instanceof HttpError ? e.message : t('common.loadError'));
        }
    };
    const routeName = routes.find((r) => r.id === resource_id)?.name ?? t('apt.allRoutes');

    return (
        <AppLayout title={t('nav.i.appointments')} wide>
            <div className="no-print"><AptTabs current="route" /></div>
            <PrintHeader title={t('apt.route.title')} filters={[{ label: t('apt.field.date'), value: dayLabel(date) }, { label: t('apt.field.route'), value: routeName }]} />
            <div className="no-print mb-4 flex flex-wrap items-end gap-2">
                <Button aria-label={t('apt.prevDay')} onClick={() => go({ date: shiftDay(date, -1) })} icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} />
                <DateField label={t('apt.field.date')} value={date} onChange={(v) => v && go({ date: v })} className="w-44" />
                <Button aria-label={t('apt.nextDay')} onClick={() => go({ date: shiftDay(date, 1) })} icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} />
                <Button onClick={() => go({ date: today() })} disabled={date === today()}>{t('apt.today')}</Button>
                {routes.length > 0 ? (
                    <Select label={t('apt.field.route')} value={resource_id ?? ''} onChange={(e) => go({ resource_id: e.target.value })} options={[{ value: '', label: t('apt.allRoutes') }, ...routes.map((r) => ({ value: r.id, label: r.name }))]} className="w-52" />
                ) : null}
                <div className="flex-1" />
                <PrintButton title={t('apt.route.title')} columns={6} />
            </div>

            {rows.length === 0 ? (
                <div className="no-print"><EmptyState icon={Truck} title={t('apt.route.empty')} description={t('apt.route.emptyDesc')} /></div>
            ) : (
                <>
                    <p className="no-print mb-3 text-[13px] text-ink-2" data-testid="route-count">{t('apt.route.summary', { n: rows.length, amount: money(total) })}</p>
                    <ol className="no-print grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3" data-testid="route-cards">
                        {rows.map((r) => (
                            <li key={r.id}>
                                <Card className="flex flex-col gap-3 p-4">
                                    <div className="flex items-start gap-3">
                                        <span className="grid size-9 shrink-0 place-items-center rounded-full bg-accent-soft text-[14px] font-semibold text-accent">{r.seq}</span>
                                        <div className="min-w-0 flex-1">
                                            <p className="text-[15px] font-semibold text-ink">{r.patient_name}</p>
                                            <p className="text-[13px] text-ink-2"><span dir="ltr" className="tabular-nums">{r.start}-{r.end}</span>{r.route ? ` · ${r.route}` : ''}{r.age !== null ? ` · ${r.age}${r.sex ? `/${r.sex.charAt(0).toUpperCase()}` : ''}` : ''}</p>
                                        </div>
                                        <AptStatusBadge status={r.status} />
                                    </div>
                                    {r.address ? (
                                        <a href={r.maps_url ?? undefined} target="_blank" rel="noreferrer" className="flex items-start gap-2 text-[14px] text-ink hover:text-accent">
                                            <MapPin className="mt-0.5 size-4 shrink-0 text-ink-3" aria-hidden /><span>{r.address}{r.city ? `, ${r.city}` : ''}</span>
                                        </a>
                                    ) : null}
                                    {r.phone ? <a href={`tel:${r.phone}`} className="flex items-center gap-2 text-[14px] text-accent"><Phone className="size-4 shrink-0" aria-hidden /><span dir="ltr">{r.phone}</span></a> : null}
                                    <div className="flex flex-wrap gap-1.5">
                                        {r.fasting ? <Badge tone="warning">{t('apt.route.fasting')}</Badge> : null}
                                        {r.tests.map((x) => <Badge key={x}>{x}</Badge>)}
                                    </div>
                                    {r.notes ? <p className="text-[13px] text-ink-2">{r.notes}</p> : null}
                                    <div className="flex items-center justify-between gap-2 border-t border-line pt-3">
                                        <span className="text-[13px] text-ink-2">{t('apt.route.collect')}: <span className="font-semibold text-ink tabular-nums">{money(r.to_collect)}</span></span>
                                        {can('appointments.create') || can('home_collections.complete') ? (
                                            r.status === 'dispatched' ? <Button size="sm" variant="primary" icon={<Check className="size-4" aria-hidden />} onClick={() => void step(r, 'collect')}>{t('apt.act.collected')}</Button>
                                                : r.status === 'confirmed' || r.status === 'requested' || r.status === 'reminded' || r.status === 'rescheduled' ? <Button size="sm" icon={<Truck className="size-4" aria-hidden />} onClick={() => void step(r, 'dispatch')}>{t('apt.act.dispatched')}</Button> : null
                                        ) : null}
                                    </div>
                                </Card>
                            </li>
                        ))}
                    </ol>
                    <table className="print-only route-print w-full border-collapse text-[11px]" data-testid="route-print">
                        <thead>
                            <tr>{['#', t('apt.col.when'), t('cn.order.patient'), t('apt.field.address'), t('patient.phone'), t('apt.tests'), t('apt.route.collect'), t('apt.route.sign')].map((h) => <th key={h} className="border border-black/60 px-1.5 py-1 text-start">{h}</th>)}</tr>
                        </thead>
                        <tbody>
                            {rows.map((r) => (
                                <tr key={r.id} className="break-inside-avoid">
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top">{r.seq}</td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top whitespace-nowrap"><span dir="ltr">{r.start}</span></td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top"><b>{r.patient_name}</b><span className="block">{r.age !== null ? `${r.age}${r.sex ? `/${r.sex.charAt(0).toUpperCase()}` : ''}` : ''}</span><span dir="ltr" className="block whitespace-nowrap">{r.patient_mrn}</span></td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top">{r.address}{r.city ? `, ${r.city}` : ''}</td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top whitespace-nowrap"><span dir="ltr">{r.phone}</span></td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top">{r.fasting ? <b>{t('apt.route.fasting')}. </b> : null}{r.tests.join(', ')}</td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top text-end whitespace-nowrap">{money(r.to_collect)}</td>
                                    <td className="border border-black/60 px-1.5 py-1.5 align-top w-24" />
                                </tr>
                            ))}
                        </tbody>
                        <tfoot><tr><td colSpan={6} className="px-1.5 py-1.5 text-end font-semibold">{t('apt.route.totalCollect')}</td><td className="px-1.5 py-1.5 text-end font-semibold whitespace-nowrap">{money(total)}</td><td /></tr></tfoot>
                    </table>
                </>
            )}
        <PrintFooter />
        </AppLayout>
    );
}
