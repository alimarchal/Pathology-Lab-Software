import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import { ArrowLeft, Search } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { FormAlert, useApiForm } from '@/components/form';
import { Badge, Button, Input, Skeleton, useToast } from '@/components/ui';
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
        <AppLayout title={t('mc.title')} wide actions={<Link href="/instruments" className="inline-flex h-9 items-center gap-2 rounded-[10px] px-3 text-sm text-ink-2 hover:bg-hover"><ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />{t('ad.ins.title')}</Link>}>
            <div className="flex flex-col gap-5">
                <ol className="flex flex-wrap gap-2 text-[13px]" aria-label={t('mc.title')}>
                    {steps.map((s) => <li key={s} aria-current={step === s ? 'step' : undefined} className={cn('rounded-full px-3 py-1.5', step === s ? 'bg-[var(--accent)] font-semibold text-white' : 'bg-surface-2 text-ink-2')}>{t(`mc.step.${s}` as MessageKey)}</li>)}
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
    return (
        <Section title={t('mc.step.pick')} hint={t('mc.addHint')}>
            <div className="flex flex-col gap-4">
                <div className="relative max-w-2xl">
                    <Search className="pointer-events-none absolute start-3 top-[38px] size-4 text-ink-3" aria-hidden />
                    <Input label={t('mc.search')} placeholder={t('mc.searchPh')} value={q} onChange={(e) => setQ(e.target.value)} className="ps-9" data-testid="machine-search" autoComplete="off" />
                </div>
                <div className="flex flex-wrap gap-2" role="group" aria-label={t('mc.allCategories')}>
                    {['', ...Object.keys(facets?.categories ?? {})].map((c) => (
                        <button key={c || 'all'} type="button" aria-pressed={cat === c} onClick={() => setCat(c)} data-testid={`cat-${c || 'all'}`}
                            className={cn('min-h-[44px] rounded-full border px-3.5 text-[13px] sm:min-h-9', cat === c ? 'border-[var(--accent)] bg-accent-soft font-semibold text-ink' : 'border-line bg-surface text-ink-2 hover:bg-hover')}>
                            {c === '' ? t('mc.allCategories') : t(`mc.cat.${c}` as MessageKey)}{c ? <span className="ms-1 text-ink-3">{facets?.categories[c]}</span> : null}
                        </button>
                    ))}
                </div>
                {page ? <p className="text-[13px] text-ink-3" role="status">{t('mc.found', { n: page.total })}</p> : null}
                {loading && !page ? <Skeleton className="h-48 w-full" /> : page && page.data.length === 0 ? <p className="text-sm text-ink-2">{t('mc.none')}</p> : (
                    <ul className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid="machine-list">
                        {page?.data.map((m) => (
                            <li key={m.id} className="flex min-w-0 flex-col gap-2 rounded-xl border border-line bg-surface p-3">
                                <div className="min-w-0"><p className="text-[12px] text-ink-3">{m.vendor}</p><p className="break-words text-[15px] font-semibold text-ink">{m.model}</p></div>
                                <div className="flex flex-wrap gap-1.5">
                                    <Badge>{t(`mc.cat.${m.category}` as MessageKey)}</Badge><Badge tone="accent">{m.interface_type.toUpperCase()}</Badge>
                                    <Badge>{t(`mc.tr.${m.transport}` as MessageKey)}{m.baud ? ` ${m.baud}` : ''}</Badge><Badge>{t(`mc.dir.${m.direction}` as MessageKey)}</Badge>
                                    {m.codes > 0 ? <Badge>{t('mc.codes', { n: m.codes })}</Badge> : m.has_results ? <Badge tone="warning">{t('mc.mappingNeeded')}</Badge> : <Badge>{m.family === 'other' ? t('mc.noOutput') : t('mc.picturesOnly')}</Badge>}
                                </div>
                                <Button className="mt-auto" onClick={() => onPick(m)} data-testid={`pick-${m.key}`}>{t('mc.pick')}</Button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Section>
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
