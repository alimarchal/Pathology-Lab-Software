import { useCallback, useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useApiForm } from '@/components/form';
import { Button, Card, Skeleton, controlClass, useToast, SelectBox } from '@/components/ui';
import { SpecField, Section, type FieldSpec } from '@/components/admin/kit';
import { MachineConnect } from '@/components/analyzer/MachineConnect';
import { A, type Envelope } from '@/lib/admin/api';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';

interface Model { id: string; key: string; vendor: string; model: string; category: string; family: string; interface_type: string; transport: string; direction: string; baud: number | null; codes: number; popularity: number; has_results: boolean; verify_note: string }
interface Page { data: Model[]; total: number; current_page: number; last_page: number }
interface Facets { categories: Record<string, number>; vendors: string[] }

export default function AddMachine() {
    const { t } = useI18n();
    const [step, setStep] = useState<'pick' | 'details' | 'connect'>('pick');
    const [chosen, setChosen] = useState<Model | null>(null);
    const [created, setCreated] = useState<{ id: string; code: string; name: string } | null>(null);
    const steps = ['pick', 'details', 'connect'] as const;
    return (
        <AppLayout title={t('mc.title')} crumbs={[{ label: t('ad.settings.i.instruments'), href: '/instruments' }, { label: t('mc.title') }]}>
            <div className="flex flex-col gap-5">
                <ol className="flex flex-wrap gap-x-5 gap-y-1 text-[13px]" aria-label={t('mc.title')}>
                    {steps.map((s) => <li key={s} aria-current={step === s ? 'step' : undefined} className={step === s ? 'font-semibold text-accent' : 'text-ink-3'}>{t(`mc.step.${s}` as MessageKey)}</li>)}
                </ol>
                {step === 'pick' ? <Pick onPick={(m) => { setChosen(m); setStep('details'); }} /> : null}
                {step === 'details' && chosen ? <Details model={chosen} onBack={() => setStep('pick')} onCreated={(c) => { setCreated(c); setStep('connect'); }} /> : null}
                {step === 'connect' && created ? <Connect created={created} /> : null}
            </div>
        </AppLayout>
    );
}

function Pick({ onPick }: { onPick: (m: Model) => void }) {
    const { t } = useI18n();
    const [q, setQ] = useState('');
    const [cat, setCat] = useState('');
    const [facets, setFacets] = useState<Facets | null>(null);
    const [page, setPage] = useState<Page | null>(null);
    const [loading, setLoading] = useState(true);
    useEffect(() => { api.get<Envelope<Facets>>(`${A}/instruments/library/facets`).then((r) => setFacets(r.data)).catch(() => undefined); }, []);
    useEffect(() => {
        let stale = false; // an older answer must never replace a newer one
        const h = setTimeout(() => {
            setLoading(true);
            api.get<Page>(`${A}/instruments/library`, { 'filter[search]': q, 'filter[category]': cat, per_page: 24 }).then((r) => { if (!stale) setPage(r); }).finally(() => { if (!stale) setLoading(false); });
        }, 200);
        return () => { stale = true; clearTimeout(h); };
    }, [q, cat]);
    const facts = (m: Model) => [
        t(`mc.cat.${m.category}` as MessageKey), m.interface_type.toUpperCase(), `${t(`mc.tr.${m.transport}` as MessageKey)}${m.baud ? ` ${m.baud}` : ''}`, t(`mc.dir.${m.direction}` as MessageKey),
        m.codes > 0 ? t('mc.codes', { n: m.codes }) : m.has_results ? t('mc.mappingNeeded') : m.family === 'other' ? t('mc.noOutput') : t('mc.picturesOnly'),
    ].join(' · ');
    return (
        <Card className="overflow-hidden">
            <div className="flex flex-wrap items-center gap-3 px-4 py-4 sm:px-5">
                <div className="relative min-w-0 flex-1 basis-64 sm:max-w-lg">
                    <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                    <input type="search" aria-label={t('mc.search')} placeholder={t('mc.searchPh')} value={q} onChange={(e) => setQ(e.target.value)} className="h-10 w-full rounded-[10px] bg-active ps-9 pe-3 text-sm text-ink placeholder:text-ink-3" data-testid="machine-search" autoComplete="off" />
                </div>
                <SelectBox aria-label={t('mc.allCategories')} value={cat} onChange={(e) => setCat(e.target.value)} className={cn(controlClass, '!w-auto max-w-full')} data-testid="machine-category">
                    <option value="">{t('mc.allCategories')}</option>
                    {Object.entries(facets?.categories ?? {}).map(([c, n]) => <option key={c} value={c}>{t(`mc.cat.${c}` as MessageKey)} ({n})</option>)}
                </SelectBox>
                {page ? <p className="text-[13px] text-ink-3" role="status">{t('mc.found', { n: page.total })}</p> : null}
            </div>
            <div className="border-t border-line">
                {loading && !page ? <Skeleton className="m-5 h-48" /> : page && page.data.length === 0 ? <p className="px-5 py-10 text-center text-sm text-ink-2">{t('mc.none')}</p> : (
                    <ul className="divide-y divide-line" data-testid="machine-list">
                        {page?.data.map((m) => (
                            <li key={m.id} className="flex items-center justify-between gap-3 px-4 py-2.5 hover:bg-hover sm:px-5">
                                <div className="min-w-0"><p className="text-[14px] font-semibold break-words text-ink">{m.vendor} {m.model}</p><p className="text-[12.5px] text-ink-3">{facts(m)}</p></div>
                                <Button size="sm" onClick={() => onPick(m)} aria-label={`${t('mc.pick')}: ${m.vendor} ${m.model}`} data-testid={`pick-${m.key}`}>{t('mc.pick')}</Button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Card>
    );
}

function Details({ model, onBack, onCreated }: { model: Model; onBack: () => void; onCreated: (c: { id: string; code: string; name: string }) => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const suggestion = useMemo(() => model.model.replace(/[^A-Za-z0-9]+/g, '').toUpperCase().slice(0, 12), [model.model]);
    const form = useApiForm<Record<string, unknown>>({ code: suggestion, name: `${model.vendor} ${model.model}`.slice(0, 150), branch_id: null, department_id: null, serial_no: '', machine_ip: '', unit_system: 'catalog' });
    const tcp = model.has_results && model.interface_type !== 'file';
    const specs: FieldSpec[] = [
        { key: 'name', label: t('mc.name'), type: 'text', required: true }, { key: 'code', label: t('mc.code'), type: 'text', required: true, upper: true },
        { key: 'branch_id', label: t('mc.branch'), type: 'lookup', lookup: 'branches', required: true }, { key: 'department_id', label: t('mc.department'), type: 'lookup', lookup: 'departments' },
        { key: 'serial_no', label: t('mc.serial'), type: 'text' },
        ...(model.codes > 0 ? [{ key: 'unit_system', label: t('mc.units'), type: 'select', hint: t('mc.unitsHint'), options: [{ value: 'catalog', label: t('mc.units.catalog') }, { value: 'si', label: t('mc.units.si') }] } as FieldSpec] : []),
        ...(tcp ? [{ key: 'machine_ip', label: t('mc.machineIp'), type: 'text', hint: t('mc.machineIpHint') } as FieldSpec] : []),
    ];
    const save = useCallback(async () => {
        try {
            const r = await form.submit<Envelope<{ id: string; code: string }>>('POST', `${A}/instruments/library/${model.id}/instruments`, { serial_no: form.data.serial_no || null, machine_ip: form.data.machine_ip || null, unit_system: form.data.unit_system || 'catalog' });
            toast.success(t('mc.created'));
            onCreated({ id: r.data.id, code: r.data.code, name: String(form.data.name) });
        } catch { /* shown in the form */ }
    }, [form, model.id, onCreated, t, toast]);
    return (
        <Section title={`${model.vendor} ${model.model}`} hint={model.verify_note}>
            <form className="flex max-w-3xl flex-col gap-4" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
                <FormAlert message={form.formError} />
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">{specs.map((s) => <SpecField key={s.key} spec={s} value={form.data[s.key]} onChange={(v) => form.set(s.key, v)} error={form.errors[s.key]} />)}</div>
                <div className="flex gap-2"><Button onClick={onBack}>{t('mc.back')}</Button><Button variant="primary" type="submit" loading={form.processing} data-testid="machine-create">{t('mc.create')}</Button></div>
            </form>
        </Section>
    );
}

function Connect({ created }: { created: { id: string; code: string; name: string } }) {
    const { t } = useI18n();
    return (
        <div className="flex flex-col gap-5">
            <p className="rounded-xl bg-success-soft p-3 text-sm text-ink" role="status">{t('mc.created')}</p>
            <MachineConnect instrumentId={created.id} instrumentName={created.name} instrumentCode={created.code} manage />
            <div><Button variant="primary" onClick={() => router.visit(`/instruments/${created.id}`)} data-testid="open-instrument">{t('mc.openInstrument')}</Button></div>
        </div>
    );
}
