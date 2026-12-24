import { useCallback, useEffect, useMemo, useRef, useState, type ChangeEvent } from 'react';
import { router } from '@inertiajs/react';
import { ImagePlus, ClipboardList, Eye, Pencil, Save, Send, ShieldCheck, Stamp, Trash2, Plus, CheckCheck, Check, Wand2 } from 'lucide-react';
import { PatientBanner } from '@/components/lab/PatientBanner';
import AppLayout from '@/layouts/AppLayout';
import { RowActions } from '@/components/datalist/RowActions';
import { Badge, Button, buttonClass, Card, Select, Sheet, Textarea, useToast } from '@/components/ui';
import { controlClass } from '@/components/ui/Field';
import { PriorityBadge, StatusBadge, useLabError } from '@/components/lab/badges';
import { CriticalCallDialog, type CriticalTarget } from '@/components/lab/ResultDialogs';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { api, http, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';

type Cell = string | number | null;
interface TableValue {
    head: string[];
    rows: Cell[][];
}
interface Section {
    key: string;
    title: string;
    field_type: 'text' | 'rich_text' | 'measurement' | 'select' | 'table';
    unit?: string | null;
    options?: Array<string | { value: string; label?: string }> | null;
    required?: boolean;
    value: string | number | TableValue | null;
    normal_low?: number | string | null;
    normal_high?: number | string | null;
    is_default?: boolean;
    confirmed_at?: string | null;
    confirm_method?: string | null;
}
interface Image {
    id: string;
    original_name: string;
    caption: string | null;
    size_bytes: number;
}
interface Report {
    order_item_id: string;
    id: string | null;
    test: { id: string; name: string; kind: string };
    template: { id: string; name: string; modality: string; version: number };
    status: 'not_started' | 'draft' | 'entered' | 'verified' | 'approved' | 'amended';
    sections: Section[];
    impression: string | null;
    normal_impression?: string | null;
    impression_source?: string | null;
    unconfirmed?: number;
    recommendation: string | null;
    is_critical: boolean;
    critical_called: boolean;
    images: Image[];
    order: { id: string; order_no: string; priority: string };
    patient: { name: string; mrn: string; sex: string; dob: string | null };
    requires_verification: boolean;
    can: { enter: boolean; verify: boolean; approve: boolean; amend: boolean; notify_critical: boolean } | null;
}

const optValue = (o: string | { value: string; label?: string }): { value: string; label: string } => (typeof o === 'string' ? { value: o, label: o } : { value: o.value, label: o.label ?? o.value });
const isTable = (v: Section['value']): v is TableValue => typeof v === 'object' && v !== null && Array.isArray((v as TableValue).head);

export default function NarrativeEdit({ report }: { report: Report }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const { can } = usePermission();
    const editableStatus = ['not_started', 'draft', 'entered'].includes(report.status);
    const canEnter = Boolean(report.can?.enter) && editableStatus;
    const [values, setValues] = useState<Record<string, Section['value']>>(() => Object.fromEntries(report.sections.map((s) => [s.key, s.value])));
    const [impression, setImpression] = useState(report.impression ?? '');
    const [recommendation, setRecommendation] = useState(report.recommendation ?? '');
    const [criticalFlag, setCriticalFlag] = useState(report.is_critical);
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [preview, setPreview] = useState(false);
    const [critical, setCritical] = useState<CriticalTarget | null>(null);
    const [amendOpen, setAmendOpen] = useState(false);
    const [amendReason, setAmendReason] = useState('');
    const [banner, setBanner] = useState<string | null>(null);
    const [confirmedLocal, setConfirmedLocal] = useState<Record<string, boolean>>({});
    const timer = useRef<number | undefined>(undefined);
    const initial = useRef(Object.fromEntries(report.sections.map((s) => [s.key, JSON.stringify(s.value)])));
    const first = useRef<HTMLTextAreaElement | HTMLInputElement | null>(null);

    useEffect(() => {
        first.current?.focus();
    }, []);

    /** a section is an unconfirmed default while the server says so, the reporter has not changed the text and has not confirmed it here */
    const isDefault = useCallback(
        (s: Section) => Boolean(s.is_default) && !confirmedLocal[s.key] && JSON.stringify(values[s.key] ?? null) === JSON.stringify(s.value ?? null),
        [confirmedLocal, values],
    );
    const mayVerify = Boolean(report.can?.verify) && report.status === 'entered' && report.requires_verification;
    const unconfirmed = report.sections.filter(isDefault);
    const allConfirmed = unconfirmed.length === 0;

    const payload = useCallback(() => ({ sections: values, impression, recommendation, is_critical: criticalFlag }), [values, impression, recommendation, criticalFlag]);

    const save = useCallback(async (): Promise<boolean> => {
        window.clearTimeout(timer.current);
        try {
            await api.put(`/lab/narrative/${report.order_item_id}`, payload());
            setDirty(false);
            return true;
        } catch (e) {
            setBanner(err(e));
            return false;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [report.order_item_id, payload]);

    const touch = () => {
        setDirty(true);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => void save(), 3000);
    };
    useEffect(() => () => window.clearTimeout(timer.current), []);

    const run = async (name: string, fn: () => Promise<void>, ok?: string) => {
        setBusy(name);
        setBanner(null);
        try {
            if (dirty && canEnter && name !== 'draft') await save();
            await fn();
            if (ok) toast.success(ok);
            router.reload({ only: ['report'] });
        } catch (e) {
            const msg = err(e);
            setBanner(msg);
            toast.error(msg);
            if (e instanceof HttpError && e.reason === 'sections_unconfirmed') focusNext('');
            if (e instanceof HttpError && e.reason === 'critical_call_required') setCritical({ resultId: report.id ?? '', name: report.test.name, narrativeItem: report.order_item_id });
        } finally {
            setBusy(null);
        }
    };
    const confirmAll = () => run('confirm-all', post('confirm-all'), t('lab.narr.confirmAllDone'));
    const insertNormal = () => run('normal', async () => {
        await api.post(`/lab/narrative/${report.order_item_id}/normal-impression`);
        setImpression(report.normal_impression ?? '');
    }, t('lab.narr.insertNormalDone'));
    const post = (verb: string, body?: unknown) => async () => {
        await api.post(`/lab/narrative/${report.order_item_id}/${verb}`, body);
    };

    const focusNext = (fromKey: string) => {
        const list = report.sections;
        const start = list.findIndex((x) => x.key === fromKey);
        const next = [...list.slice(start + 1), ...list.slice(0, start)].find((x) => isDefault(x) && x.key !== fromKey);
        window.setTimeout(() => document.getElementById(`sec-${next ? next.key : 'impression'}`)?.focus(), 30);
    };

    const confirmSection = async (key: string) => {
        setConfirmedLocal((c) => ({ ...c, [key]: true }));
        setBusy(`confirm-${key}`);
        setBanner(null);
        try {
            if (dirty) await save();
            await api.post(`/lab/narrative/${report.order_item_id}/sections/${key}/confirm`);
            router.reload({ only: ['report'] });
            focusNext(key);
        } catch (e) {
            setConfirmedLocal((c) => ({ ...c, [key]: false }));
            setBanner(err(e));
        } finally {
            setBusy(null);
        }
    };

    const upload = async (e: ChangeEvent<HTMLInputElement>) => {
        const files = Array.from(e.target.files ?? []);
        e.target.value = '';
        for (const f of files) {
            const fd = new FormData();
            fd.append('image', f);
            try {
                await http('POST', `/lab/narrative/${report.order_item_id}/images`, { body: fd });
                toast.success(t('lab.narr.imageAdded', { name: f.name }));
            } catch (x) {
                toast.error(err(x));
            }
        }
        router.reload({ only: ['report'] });
    };

    const setValue = (key: string, v: Section['value']) => {
        setValues((s) => ({ ...s, [key]: v }));
        touch();
    };

    const age = useMemo(() => {
        if (!report.patient.dob) return '';
        const y = Math.floor((Date.now() - new Date(report.patient.dob).getTime()) / 31557600000);
        return `${y}y`;
    }, [report.patient.dob]);

    const amend = async () => {
        if (amendReason.trim().length < 5) {
            setBanner(t('lab.amend.reasonHint'));
            return;
        }
        await run('amend', async () => {
            await api.post(`/lab/narrative/${report.order_item_id}/amend`, { ...payload(), reason: amendReason });
            setAmendOpen(false);
            setAmendReason('');
        }, t('lab.amend.done'));
    };

    return (
        <AppLayout title={t('lab.narr.title', { test: report.test.name })} subtitle={<><span className="ltr-iso">{report.order.order_no}</span> · {report.template.name}</>}>
            <div className="sticky top-14 z-10 mb-4 flex flex-col gap-2 rounded-2xl bg-surface px-4 py-2.5 max-md:gap-1.5 max-md:px-3 max-md:py-2 shadow-[var(--shadow-md)]" data-testid="narr-bar">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <PatientBanner name={report.patient.name} mrn={report.patient.mrn} dob={report.patient.dob} sex={report.patient.sex} age={age}>
                        <PriorityBadge priority={report.order.priority} />
                        <StatusBadge status={report.status === 'not_started' ? 'pending' : report.status} />
                    </PatientBanner>
                    <div className="ms-auto flex flex-wrap items-center gap-2">
                        {canEnter ? <span aria-live="polite" className="text-[12px] text-ink-3 max-md:sr-only">{dirty ? t('lab.narr.unsaved') : t('lab.sheet.allSaved')}</span> : null}
                        {canEnter ? <Button size="sm" icon={<Save className="size-4" aria-hidden />} loading={busy === 'draft'} onClick={() => void run('draft', async () => { await save(); }, t('lab.sheet.saved'))} data-testid="narr-save">{t('lab.sheet.saveDraft')}</Button> : null}
                        {canEnter ? <Button size="sm" variant="primary" icon={<Send className="size-4" aria-hidden />} loading={busy === 'submit'} onClick={() => void run('submit', post('submit'), t('lab.sheet.submitted'))} data-testid="narr-submit">{t('lab.sheet.submit')}</Button> : null}
                        {mayVerify ? <Button size="sm" variant={canEnter ? 'secondary' : 'primary'} icon={<ShieldCheck className="size-4" aria-hidden />} loading={busy === 'verify'} onClick={() => void run('verify', post('verify'), t('lab.sheet.verified', { n: 1 }))} data-testid="narr-verify">{t('lab.sheet.verify')}</Button> : null}
                        {report.can?.approve && ['entered', 'verified'].includes(report.status) ? <Button size="sm" variant={canEnter || mayVerify ? 'secondary' : 'primary'} icon={<Stamp className="size-4" aria-hidden />} loading={busy === 'approve'} onClick={() => void run('approve', post('approve'), t('lab.sheet.approved', { n: 1 }))} data-testid="narr-approve">{t('lab.narr.sign')}</Button> : null}
                        <Button size="sm" icon={<Eye className="size-4" aria-hidden />} onClick={() => setPreview(true)} data-testid="narr-preview">{t('lab.narr.preview')}</Button>
                        <RowActions
                            label={t('lab.sheet.more')}
                            actions={[
                                { key: 'amend', label: t('lab.amend.title'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, onClick: () => setAmendOpen(true), hidden: !(report.can?.amend && ['verified', 'approved', 'amended'].includes(report.status)) },
                                { key: 'order', label: t('lab.openOrder'), icon: <ClipboardList className="size-4 text-ink-3" aria-hidden />, href: `/orders/${report.order.id}`, hidden: !can('orders.view') },
                            ]}
                        />
                    </div>
                </div>
                {banner ? <p role="alert" className="rounded-lg bg-danger-soft px-3 py-1.5 text-[13px] font-medium text-danger">{banner}</p> : null}
            </div>

            <div className="grid gap-4 xl:grid-cols-[minmax(0,1fr)_300px]">
                <Card className="divide-y divide-line">
                    <div className="flex flex-col gap-4 p-4 sm:p-5">
                        {editableStatus ? (
                            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-[13px]">
                                <p className="min-w-0 flex-1 basis-72"><span data-testid="narr-unconfirmed" className={allConfirmed ? 'text-success' : 'font-medium text-warning'}>{allConfirmed ? t('lab.narr.allReviewed') : t('lab.narr.unconfirmedN', { n: unconfirmed.length })}</span>{allConfirmed ? null : <span className="block text-ink-3">{t('lab.narr.hint')}</span>}</p>
                                {canEnter && !allConfirmed ? <Button size="sm" icon={<CheckCheck className="size-4" aria-hidden />} loading={busy === 'confirm-all'} onClick={() => void confirmAll()} data-testid="narr-confirm-all">{t('lab.narr.confirmAll')}</Button> : null}
                            </div>
                        ) : null}
                        {report.sections.map((s, i) => (
                            <SectionField key={s.key} s={s} value={values[s.key] ?? null} readOnly={!canEnter} edited={JSON.stringify(values[s.key]) !== initial.current[s.key]} onChange={(v) => setValue(s.key, v)} inputRef={i === 0 ? first : undefined} isDefault={isDefault(s)} onConfirm={canEnter ? () => void confirmSection(s.key) : undefined} confirming={busy === `confirm-${s.key}`} />
                        ))}
                    </div>
                    <div className="flex flex-col gap-4 p-4 sm:p-5">
                        <Textarea id="sec-impression" label={t('lab.narr.impression')} required value={impression} readOnly={!canEnter} rows={4} hint={canEnter ? t('lab.narr.impressionHint') : undefined} onChange={(e) => { setImpression(e.target.value); touch(); }} data-testid="narr-impression" />
                        {canEnter && report.normal_impression && impression.trim() === '' ? (
                            <div className="flex flex-wrap items-center gap-2">
                                <Button size="sm" icon={<Wand2 className="size-4" aria-hidden />} disabled={!allConfirmed} loading={busy === 'normal'} onClick={() => void insertNormal()} data-testid="narr-insert-normal">{t('lab.narr.insertNormal')}</Button>
                                {!allConfirmed ? <span className="text-[13px] text-ink-3">{t('lab.narr.insertNormalHint')}</span> : null}
                            </div>
                        ) : report.impression_source === 'normal_inserted' ? <p className="text-[13px] text-ink-3" data-testid="narr-normal-inserted">{t('lab.narr.normalInsertedNote')}</p> : null}
                        <Textarea label={t('lab.narr.recommendation')} value={recommendation} readOnly={!canEnter} rows={2} onChange={(e) => { setRecommendation(e.target.value); touch(); }} />
                        <label className="inline-flex items-center gap-2.5 text-sm text-ink">
                            <input type="checkbox" checked={criticalFlag} disabled={!canEnter} onChange={(e) => { setCriticalFlag(e.target.checked); touch(); }} className="size-[18px] accent-[var(--accent)]" />
                            {t('lab.narr.criticalFinding')}
                        </label>
                        {criticalFlag && report.id && !report.critical_called && report.can?.notify_critical ? (
                            <div><Button variant="danger" size="sm" onClick={() => setCritical({ resultId: report.id ?? '', name: report.test.name, narrativeItem: report.order_item_id })}>{t('lab.critical.call')}</Button></div>
                        ) : report.critical_called ? <p className="text-[13px] font-medium text-success">{t('lab.critical.called')}</p> : null}
                    </div>
                </Card>
                <Card className="h-fit p-4 sm:p-5">
                    <h2 className="mb-3 text-[14px] font-semibold text-ink">{t('lab.narr.images')}</h2>
                    {report.images.length === 0 ? <p className="text-[13px] text-ink-3">{t('lab.narr.noImages')}</p> : (
                        <ul className="grid grid-cols-2 gap-2" data-testid="narr-images">{report.images.map((im) => <li key={im.id}><Thumb image={im} /></li>)}</ul>
                    )}
                    {canEnter ? (
                        <>
                            <label className={buttonClass('secondary', 'md', 'mt-3 w-full cursor-pointer focus-within:shadow-[var(--ring)]')}>
                                <ImagePlus className="size-4" aria-hidden />{t('lab.narr.addImage')}
                                <input type="file" accept="image/jpeg,image/png,image/webp" multiple className="sr-only" onChange={(e) => void upload(e)} data-testid="narr-image-input" />
                            </label>
                            <p className="mt-1.5 text-[12px] text-ink-3">{t('lab.narr.imagesHint')}</p>
                        </>
                    ) : null}
                </Card>
            </div>

            <Sheet open={preview} onClose={() => setPreview(false)} placement="right" title={t('lab.narr.preview')} description={`${report.template.name} · ${formatDate(new Date())}`}>
                <div className="flex flex-col gap-3 text-[14px]" data-testid="narr-preview-body">
                    <p className="font-semibold">{report.patient.name} <span className="ltr-iso font-normal text-ink-3">{report.patient.mrn}</span></p>
                    {report.sections.map((s) => (
                        <div key={s.key}>
                            <p className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{s.title}</p>
                            {isDefault(s) ? <p className="mb-0.5 text-[12px] font-medium text-warning">{t('lab.narr.previewUnconfirmed')}</p> : null}
                            <PreviewValue s={s} v={isDefault(s) ? null : values[s.key] ?? null} />
                        </div>
                    ))}
                    <div className="border-t border-line pt-3"><p className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('lab.narr.impression')}</p><p className="whitespace-pre-wrap font-medium">{impression || '–'}</p></div>
                    {recommendation ? <div><p className="text-[12px] font-semibold tracking-wide text-ink-3 uppercase">{t('lab.narr.recommendation')}</p><p className="whitespace-pre-wrap">{recommendation}</p></div> : null}
                </div>
            </Sheet>
            <Sheet
                open={amendOpen} onClose={() => setAmendOpen(false)} placement="center" title={t('lab.amend.title')} description={t('lab.narr.amendDesc')}
                footer={<><Button onClick={() => setAmendOpen(false)}>{t('common.cancel')}</Button><Button variant="primary" loading={busy === 'amend'} onClick={() => void amend()}>{t('lab.amend.save')}</Button></>}
            >
                <Textarea label={t('lab.amend.reason')} value={amendReason} onChange={(e) => setAmendReason(e.target.value)} hint={t('lab.amend.reasonHint')} rows={3} data-autofocus />
            </Sheet>
            <CriticalCallDialog target={critical} onClose={() => setCritical(null)} onLogged={() => router.reload({ only: ['report'] })} />
        </AppLayout>
    );
}

function PreviewValue({ s, v }: { s: Section; v: Section['value'] }) {
    if (isTable(v)) {
        return (
            <table className="mt-1 w-full border-collapse text-[13px]"><thead><tr>{v.head.map((h, i) => <th key={i} className="border border-line px-2 py-1 text-start">{h}</th>)}</tr></thead>
                <tbody>{v.rows.map((r, i) => <tr key={i}>{r.map((c, j) => <td key={j} className="border border-line px-2 py-1">{c ?? ''}</td>)}</tr>)}</tbody></table>
        );
    }
    return <p className="whitespace-pre-wrap">{v === null || v === '' ? '–' : String(v)}{v !== null && v !== '' && s.unit ? ` ${s.unit}` : ''}</p>;
}

function SectionField(props: { s: Section; value: Section['value']; readOnly: boolean; edited: boolean; onChange: (v: Section['value']) => void; inputRef?: React.MutableRefObject<HTMLTextAreaElement | HTMLInputElement | null>; isDefault: boolean; onConfirm?: () => void; confirming: boolean }) {
    const { t } = useI18n();
    const { s, isDefault, onConfirm, confirming } = props;
    const field = <SectionControl {...props} />;
    return (
        <div
            data-testid={`section-${s.key}`} data-default={isDefault ? 'true' : 'false'}
            onKeyDown={(e) => { if ((e.ctrlKey || e.metaKey) && e.key === 'Enter' && isDefault && onConfirm) { e.preventDefault(); onConfirm(); } }}
            className={cn('flex flex-col gap-1.5', isDefault && 'rounded-lg border-s-4 border-warning bg-warning-soft/40 py-2 ps-3 pe-2')}
        >
            {field}
            {isDefault ? (
                <div className="flex flex-wrap items-center gap-2">
                    <Badge tone="warning">{t('lab.narr.defaultBadge')}</Badge>
                    {onConfirm ? <Button size="sm" icon={<Check className="size-4" aria-hidden />} loading={confirming} onClick={onConfirm} aria-label={`${t('lab.narr.confirm')}: ${s.title}`} data-testid={`confirm-${s.key}`} title={t('lab.narr.confirmHint')}>{t('lab.narr.confirm')}</Button> : null}
                </div>
            ) : null}
        </div>
    );
}

function SectionControl({ s, value, readOnly, edited, onChange, inputRef }: { s: Section; value: Section['value']; readOnly: boolean; edited: boolean; onChange: (v: Section['value']) => void; inputRef?: React.MutableRefObject<HTMLTextAreaElement | HTMLInputElement | null> }) {
    const { t } = useI18n();
    const label = (
        <span className="flex items-center gap-2">{s.title}{s.required ? <span className="text-danger" aria-hidden>*</span> : null}{edited ? <span className="rounded bg-accent-soft px-1.5 text-[11px] font-medium text-accent">{t('lab.narr.edited')}</span> : null}</span>
    );
    const id = `sec-${s.key}`;
    if (s.field_type === 'measurement') {
        const n = Number(value);
        const lo = s.normal_low === null || s.normal_low === undefined ? null : Number(s.normal_low);
        const hi = s.normal_high === null || s.normal_high === undefined ? null : Number(s.normal_high);
        const out = value !== null && value !== '' && Number.isFinite(n) && ((lo !== null && n < lo) || (hi !== null && n > hi));
        return (
            <div className="flex flex-col gap-1.5 sm:max-w-sm">
                <label htmlFor={id} className="text-[13px] font-medium text-ink-2">{label}</label>
                <div className="flex items-center gap-2">
                    <input id={id} ref={(el) => { if (inputRef) inputRef.current = el; }} inputMode="decimal" readOnly={readOnly} value={value === null ? '' : String(value)} onChange={(e) => onChange(e.target.value)} className={cn(controlClass, 'tabular-nums', out && 'font-semibold shadow-[0_0_0_2px_var(--danger)]')} />
                    {s.unit ? <span className="text-sm text-ink-2">{s.unit}</span> : null}
                </div>
                {lo !== null || hi !== null ? <p className={cn('text-xs', out ? 'font-semibold text-danger' : 'text-ink-3')}>{t('lab.narr.normal', { range: `${lo ?? ''}–${hi ?? ''}` })}{out ? ` · ${t('lab.narr.outside')}` : ''}</p> : null}
            </div>
        );
    }
    if (s.field_type === 'select') {
        const opts = (s.options ?? []).map(optValue);
        return <Select label={s.title} id={id} required={s.required} disabled={readOnly} value={value === null ? '' : String(value)} onChange={(e) => onChange(e.target.value)} options={[{ value: '', label: s.required ? t('lab.narr.chooseRequired') : '–' }, ...opts]} />;
    }
    if (s.field_type === 'table') {
        const tv: TableValue = isTable(value) ? value : { head: ['Item', 'Value'], rows: [] };
        const setCell = (r: number, c: number, v: string) => onChange({ ...tv, rows: tv.rows.map((row, i) => (i === r ? row.map((x, j) => (j === c ? v : x)) : row)) });
        return (
            <div className="flex flex-col gap-1.5">
                <span className="text-[13px] font-medium text-ink-2">{label}</span>
                <div className="overflow-x-auto"><table className="w-full border-collapse text-[14px]"><thead><tr>{tv.head.map((h, i) => <th key={i} scope="col" className="border border-line px-2 py-1 text-start text-[12px]">{h}</th>)}<th className="w-10"><span className="sr-only">{t('common.dismiss')}</span></th></tr></thead>
                    <tbody>{tv.rows.map((row, r) => (
                        <tr key={r}>{row.map((c, ci) => <td key={ci} className="border border-line p-0"><input aria-label={`${s.title} ${tv.head[ci] ?? ''} ${r + 1}`} readOnly={readOnly} value={c === null ? '' : String(c)} onChange={(e) => setCell(r, ci, e.target.value)} className="h-9 w-full bg-transparent px-2" /></td>)}
                            <td>{!readOnly ? <button aria-label={t('lab.narr.removeRow')} onClick={() => onChange({ ...tv, rows: tv.rows.filter((_, i) => i !== r) })} className="grid size-8 place-items-center text-ink-3 hover:text-danger"><Trash2 className="size-4" aria-hidden /></button> : null}</td></tr>
                    ))}</tbody></table></div>
                {!readOnly ? <div><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => onChange({ ...tv, rows: [...tv.rows, tv.head.map(() => '')] })}>{t('lab.narr.addRow')}</Button></div> : null}
            </div>
        );
    }
    return (
        <div className="flex flex-col gap-1.5">
            <label htmlFor={id} className="text-[13px] font-medium text-ink-2">{label}</label>
            <textarea id={id} ref={(el) => { if (inputRef) inputRef.current = el; }} readOnly={readOnly} rows={Math.min(8, Math.max(2, Math.ceil(String(value ?? '').length / 90)))} value={value === null ? '' : String(value)} onChange={(e) => onChange(e.target.value)} className={cn(controlClass, 'h-auto min-h-16 py-2 leading-snug')} />
        </div>
    );
}

function Thumb({ image }: { image: Image }) {
    const [url, setUrl] = useState<string | null>(null);
    useEffect(() => {
        let live = true;
        api.post<{ data: { download: { url: string }; thumbnail: { url: string } | null } }>(`/attachments/${image.id}/link`).then((r) => live && setUrl((r.data.thumbnail ?? r.data.download).url)).catch(() => undefined);
        return () => { live = false; };
    }, [image.id]);
    return (
        <figure className="overflow-hidden rounded-lg bg-surface-2">
            {url ? <img src={url} alt={image.caption ?? image.original_name} className="aspect-square w-full object-cover" /> : <div className="aspect-square w-full animate-pulse bg-active" aria-hidden />}
            <figcaption className="truncate px-2 py-1 text-[11px] text-ink-3">{image.original_name}</figcaption>
        </figure>
    );
}

