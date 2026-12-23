import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore, type KeyboardEvent } from 'react';
import { router } from '@inertiajs/react';
import { Check, ChevronDown, ChevronRight, CheckCheck, ClipboardList, Copy, FileText, History, PhoneCall, Save, Send, ShieldCheck, Stamp, TriangleAlert } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, LinkButton, useToast } from '@/components/ui';
import { RowActions } from '@/components/datalist/RowActions';
import { PrintButton, PrintHeader } from '@/components/print';
import { PriorityBadge, StatusBadge, TatBadge, useLabError } from '@/components/lab/badges';
import { ResultRow } from '@/components/lab/ResultRow';
import { PatientBanner } from '@/components/lab/PatientBanner';
import { NotPerformedStrip } from '@/components/lab/NotPerformed';
import { ImageStrip } from '@/components/lab/AnalyzerImages';
import { AmendDialog, CriticalCallDialog, type AmendTarget, type CriticalTarget } from '@/components/lab/ResultDialogs';
import { AiPanel } from '@/components/ai/AiPanel';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { api, HttpError } from '@/lib/http';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';
import { rowKey, SheetStore } from '@/lib/lab/sheetStore';
import type { Sheet, SheetSection } from '@/lib/lab/types';

interface Props {
    sheet: Sheet;
}

/** The server refuses to approve an unverified result where verification is required, so the button is not offered. */
const approvable = (s: SheetSection) => s.can.approve && (s.status === 'verified' || (s.status === 'resulted' && !s.verify_first));

export default function ResultSheet({ sheet }: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const { can } = usePermission();
    const storeRef = useRef<SheetStore | null>(null);
    if (storeRef.current === null) storeRef.current = new SheetStore(sheet.order.id, sheet);
    const store = storeRef.current;
    const lastSheet = useRef(sheet);
    const [critical, setCritical] = useState<CriticalTarget | null>(null);
    const [amend, setAmend] = useState<AmendTarget | null>(null);
    const [closed, setClosed] = useState<Record<string, boolean>>({});
    const [busy, setBusy] = useState<string | null>(null);
    const [banner, setBanner] = useState<string | null>(null);
    const gridRef = useRef<HTMLDivElement>(null);
    const focused = useRef(false);

    const sections = useMemo(() => sheet.departments.flatMap((d) => d.sections.map((s) => ({ dept: d.department, s }))), [sheet]);
    const anyEnter = sections.some(({ s }) => s.can.enter && !s.narrative && !['verified', 'approved'].includes(s.status));
    const anyVerify = sections.some(({ s }) => s.can.verify && s.status === 'resulted');
    const anyApprove = sections.some(({ s }) => approvable(s));
    const openConflicts = sections.reduce((n, { s }) => n + s.rows.filter((r) => r.conflict).length, 0);

    // fresh server data (after verify/approve/prefill) merges into the store; unsaved typing survives
    useEffect(() => {
        if (lastSheet.current !== sheet) {
            lastSheet.current = sheet;
            store.load(sheet);
        }
    }, [sheet, store]);
    useEffect(() => () => store.dispose(), [store]);

    // saveState / progress re-render the header only (cheap: counters over <= 150 rows)
    useSyncExternalStore(store.subscribeAgg, () => `${store.saveState}|${store.dirtyCount()}|${store.lastSavedAt?.getTime() ?? 0}|${store.pendingCriticalIds().length}`);

    // ONE primary action per screen: the next step for this person (enter -> verify -> approve); the others stay secondary.
    // Once everything is handed over, a person who may verify or approve no longer needs Save / Submit in the way; typing brings them back.
    const mayEnter = anyEnter && can('results.enter');
    const toSubmit = sections.some(({ s }) => s.can.enter && !s.narrative && (['pending', 'sample_collected', 'in_progress'].includes(s.status) || store.unsubmitted(s)));
    const showEntry = toSubmit || !(anyVerify || anyApprove);
    const primary: 'submit' | 'verify' | 'approve' | null = mayEnter && toSubmit ? 'submit' : anyVerify ? 'verify' : anyApprove ? 'approve' : mayEnter ? 'submit' : null;
    const uncalled = store.pendingCriticalIds();

    const reload = useCallback(() => router.reload({ only: ['sheet'] }), []);

    // prefill qualitative defaults as drafts once, then land on the first empty input
    useEffect(() => {
        const needsPrefill = sections.some(({ s }) => s.can.enter && s.rows.some((r) => r.kind === 'parameter' && r.editable && r.default_value && !r.result));
        if (!needsPrefill) return;
        api.post('/lab/orders/' + sheet.order.id + '/results/prefill').then(reload).catch(() => undefined);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (focused.current) return;
        const inputs = Array.from(gridRef.current?.querySelectorAll<HTMLInputElement>('input[data-grid]') ?? []);
        if (inputs.length === 0) return;
        focused.current = true;
        (inputs.find((i) => i.value === '') ?? inputs[0])?.focus();
    }, [sheet]);

    store.onCritical = (ids) => {
        const first = ids[0];
        if (first) setCritical({ resultId: first, name: t('lab.critical.several', { n: ids.length }) });
    };

    const guard = async (name: string, fn: () => Promise<void>) => {
        setBusy(name);
        setBanner(null);
        try {
            await fn();
        } catch (e) {
            // the server names the refused parameter: say which row it is and go there
            const pid = e instanceof HttpError ? e.context?.parameter_id : undefined;
            const at = typeof pid === 'string' ? sections.flatMap(({ s }) => s.rows.map((r) => ({ key: rowKey(s.order_item_id, r.parameter_id), row: r }))).find((x) => x.row.parameter_id === pid) : undefined;
            const msg = at ? `${at.row.name}: ${err(e)}` : err(e);
            if (at) gridRef.current?.querySelector<HTMLInputElement>(`input[data-key="${at.key}"]`)?.focus();
            setBanner(msg);
            toast.error(msg);
            if (e instanceof HttpError && e.reason === 'critical_call_required') {
                const id = store.pendingCriticalIds()[0];
                if (id) setCritical({ resultId: id, name: t('lab.critical.pending') });
            }
        } finally {
            setBusy(null);
        }
    };

    const flush = async () => {
        await store.save('enter');
    };

    const saveDraft = () => guard('draft', async () => {
        await store.save('draft');
        toast.success(t('lab.sheet.saved'));
    });
    const submit = () => guard('submit', async () => {
        await flush();
        const unconfirmed = sections.reduce((n, { s }) => n + store.progress(s).unconfirmed, 0);
        toast.success(unconfirmed ? t('lab.sheet.submittedDefaults', { n: unconfirmed }) : t('lab.sheet.submitted'));
        reload();
    });
    const workflow = (kind: 'verify' | 'approve', itemIds?: string[]) => guard(kind, async () => {
        await flush();
        const res = await api.post<{ data: { verified?: number; approved?: number; skipped: Array<{ result_id: string; reason: string }> } }>(`/lab/orders/${sheet.order.id}/results/${kind}`, itemIds ? { order_item_ids: itemIds } : {});
        const done = res.data.verified ?? res.data.approved ?? 0;
        const reasons = Array.from(new Set(res.data.skipped.map((x) => x.reason)));
        toast.success(t(kind === 'verify' ? 'lab.sheet.verified' : 'lab.sheet.approved', { n: done }));
        if (reasons.length) setBanner(reasons.map((r) => t(`lab.err.${r}` as 'lab.err.self_approval')).join(' · '));
        reload();
    });
    const sectionAction = (name: string, url: string, doneKey: 'lab.sheet.confirmed' | 'lab.sheet.allNormal') => guard(name, async () => {
        await store.save('draft');
        const res = await api.post<{ data: { confirmed?: number; entered?: number } }>(url);
        toast.success(t(doneKey, { n: res.data.confirmed ?? res.data.entered ?? 0 }));
        reload();
    });

    // keyboard grid: Enter / ArrowDown next cell, Shift+Enter / ArrowUp previous. Ctrl+S saves.
    const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
        const el = e.target as HTMLElement;
        if (!el.matches('input[data-grid]')) return;
        const down = (e.key === 'Enter' && !e.shiftKey) || e.key === 'ArrowDown';
        const up = (e.key === 'Enter' && e.shiftKey) || e.key === 'ArrowUp';
        if (!down && !up) return;
        e.preventDefault();
        if (el.dataset.key) store.resolveOption(el.dataset.key);
        const all = Array.from(gridRef.current?.querySelectorAll<HTMLInputElement>('input[data-grid]') ?? []);
        const i = all.indexOf(el as HTMLInputElement);
        const next = all[i + (down ? 1 : -1)];
        if (next) next.focus();
        else if (down) document.getElementById('sheet-submit')?.focus();
    };
    useEffect(() => {
        const onKey = (e: globalThis.KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                void saveDraft();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const jump = (id: string) => {
        setClosed((c) => ({ ...c, [id]: false }));
        window.setTimeout(() => document.getElementById(`sec-${id}`)?.scrollIntoView({ block: 'start', behavior: 'smooth' }), 30);
    };

    const p = sheet.patient;
    const saveLabel = store.saveState === 'saving' ? t('lab.sheet.saving') : store.saveState === 'error' ? t('lab.sheet.saveError') : store.dirtyCount() > 0 ? t('lab.sheet.unsaved', { n: store.dirtyCount() }) : t('lab.sheet.allSaved');

    return (
        <AppLayout title={t('lab.sheet.title', { order: sheet.order.order_no })} subtitle={formatDate(sheet.order.ordered_at, true)}>
            <PrintHeader title={`${t('lab.sheet.title', { order: sheet.order.order_no })} - ${p.name} (${p.mrn})`} />

            <div className="no-print sticky top-14 z-10 mb-4 flex flex-col gap-2 rounded-2xl bg-surface px-4 py-2.5 max-md:gap-1.5 max-md:px-3 max-md:py-2 shadow-[var(--shadow-md)]" data-testid="sheet-bar">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <PatientBanner name={p.name} mrn={p.mrn} dob={p.dob} sex={p.sex} age={p.age} note={p.is_pregnant ? t('lab.sheet.pregnant') : null}>
                        <PriorityBadge priority={sheet.order.priority} />
                    </PatientBanner>
                    <div className="ms-auto flex flex-wrap items-center gap-2">
                        {anyEnter ? <span aria-live="polite" data-testid="save-state" className={cn('text-[12px]', store.saveState === 'error' ? 'font-semibold text-danger' : 'text-ink-3 max-md:sr-only')}>{saveLabel}</span> : null}
                        {anyEnter && showEntry ? <Button size="sm" icon={<Save className="size-4" aria-hidden />} loading={busy === 'draft'} onClick={() => void saveDraft()} data-testid="save-draft">{t('lab.sheet.saveDraft')}</Button> : null}
                        {mayEnter && showEntry ? <Button id="sheet-submit" size="sm" variant={primary === 'submit' ? 'primary' : 'secondary'} icon={<Send className="size-4" aria-hidden />} loading={busy === 'submit'} onClick={() => void submit()} data-testid="submit-results">{t('lab.sheet.submit')}</Button> : null}
                        {anyVerify ? <Button size="sm" variant={primary === 'verify' ? 'primary' : 'secondary'} icon={<ShieldCheck className="size-4" aria-hidden />} loading={busy === 'verify'} onClick={() => void workflow('verify')} data-testid="verify-all">{t('lab.sheet.verify')}</Button> : null}
                        {anyApprove ? <Button size="sm" variant={primary === 'approve' ? 'primary' : 'secondary'} icon={<Stamp className="size-4" aria-hidden />} loading={busy === 'approve'} onClick={() => void workflow('approve')} data-testid="approve-all">{t('lab.sheet.approve')}</Button> : null}
                        <span className="max-md:hidden"><PrintButton title={t('lab.sheet.title', { order: sheet.order.order_no })} iconOnly /></span>
                        <RowActions
                            label={t('lab.sheet.more')}
                            actions={[
                                { key: 'preview', label: t('lab.sheet.preview'), icon: <FileText className="size-4 text-ink-3" aria-hidden />, hidden: !can('reports.print'), onClick: () => window.open(`/orders/${sheet.order.id}/report-preview`, '_blank', 'noopener') },
                                { key: 'order', label: t('lab.openOrder'), icon: <ClipboardList className="size-4 text-ink-3" aria-hidden />, hidden: !can('orders.view'), href: `/orders/${sheet.order.id}` },
                                { key: 'history', label: t('lab.sheet.history'), icon: <History className="size-4 text-ink-3" aria-hidden />, href: `/lab/results?filter[order_no]=${encodeURIComponent(sheet.order.order_no)}` },
                            ]}
                        />
                    </div>
                </div>
                {sections.length > 1 ? (
                    <nav aria-label={t('lab.sheet.jump')} className="flex max-md:hidden flex-wrap gap-1.5">
                        {sections.map(({ s }) => <JumpChip key={s.order_item_id} store={store} s={s} onJump={jump} />)}
                    </nav>
                ) : null}
                {uncalled.length > 0 ? (
                    <div role="status" className="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-lg bg-danger-soft px-3 py-1.5 text-[13px] font-semibold text-danger" data-testid="critical-pending">
                        <PhoneCall className="size-4 shrink-0" aria-hidden /><span>{t('lab.queue.criticalBanner', { n: uncalled.length })}</span>
                        {uncalled[0] ? <button type="button" onClick={() => setCritical({ resultId: uncalled[0] as string, name: t('lab.critical.pending') })} className="rounded underline underline-offset-2">{t('lab.critical.call')}</button> : null}
                    </div>
                ) : null}
                {openConflicts > 0 ? <p role="status" className="rounded-lg bg-warning-soft px-3 py-1.5 text-[13px] font-medium text-warning" data-testid="conflict-banner">{t('an.conflict.N', { n: openConflicts })}</p> : null}
                {banner ? <p role="alert" className="rounded-lg bg-danger-soft px-3 py-1.5 text-[13px] font-medium text-danger" data-testid="sheet-banner">{banner}</p> : null}
            </div>
            {sheet.range_review && sheet.range_review.unreviewed > 0 ? <p role="status" className="no-print mb-4 flex items-center gap-2 px-1 text-[13px] text-warning" data-testid="range-review-banner"><TriangleAlert className="size-4 shrink-0" aria-hidden /><span>{t('cso.sheet.banner', { n: sheet.range_review.unreviewed })} {sheet.range_review.blocking ? t('cso.sheet.blocking') : t('cso.sheet.printNote')}</span></p> : null}

            {sheet.order_images && sheet.order_images.length > 0 ? <div className="mb-4 overflow-hidden rounded-2xl border border-line"><ImageStrip images={sheet.order_images} canEdit={can('results.enter') || can('results.verify')} testId="order-images" /></div> : null}

            <div ref={gridRef} onKeyDown={onKeyDown} className="flex flex-col gap-4" data-testid="sheet-grid">
                {sections.map(({ dept, s }) => (
                    <SectionCard
                        key={s.order_item_id} store={store} orderId={sheet.order.id} dept={dept} s={s} open={!closed[s.order_item_id]} busy={busy} single={sections.length === 1}
                        onToggle={() => setClosed((c) => ({ ...c, [s.order_item_id]: !c[s.order_item_id] }))}
                        onCall={(resultId, name) => setCritical({ resultId, name })}
                        onAmend={(resultId, name, value, crit) => setAmend({ resultId, name, value, critical: crit })}
                        canAmend={can('results.amend')}
                        onConfirm={() => void sectionAction('confirm', `/lab/orders/${sheet.order.id}/results/items/${s.order_item_id}/confirm`, 'lab.sheet.confirmed')}
                        onAllNormal={() => void sectionAction('normal', `/lab/orders/${sheet.order.id}/results/items/${s.order_item_id}/all-normal`, 'lab.sheet.allNormal')}
                        onVerify={() => void workflow('verify', [s.order_item_id])}
                        onApprove={() => void workflow('approve', [s.order_item_id])}
                    />
                ))}
            </div>

            <div className="mt-6"><AiPanel orderId={sheet.order.id} /></div>

            <CriticalCallDialog target={critical} onClose={() => setCritical(null)} onLogged={(id) => { store.markCalled(id); reload(); }} />
            <AmendDialog target={amend} onClose={() => setAmend(null)} onDone={reload} />
        </AppLayout>
    );
}

function JumpChip({ store, s, onJump }: { store: SheetStore; s: SheetSection; onJump: (id: string) => void }) {
    useSyncExternalStore(store.subscribeAgg, () => store.progress(s).filled);
    const pr = s.narrative ? null : store.progress(s);
    return (
        <button onClick={() => onJump(s.order_item_id)} className="rounded-full bg-active px-3 py-1 text-[13px] font-medium text-ink-2 hover:bg-[var(--border-strong)] hover:text-ink">
            {s.test.code}
            {pr ? <span className={cn('ms-1.5 tabular-nums', pr.filled === pr.total ? 'text-success' : 'text-ink-2')}>{pr.filled}/{pr.total}</span> : null}
            {pr && pr.critical > 0 ? <span className="ms-1 font-bold text-danger">!</span> : null}
        </button>
    );
}

interface CardProps {
    store: SheetStore;
    orderId: string;
    dept: string;
    s: SheetSection;
    open: boolean;
    busy: string | null;
    /** the only test on the sheet: verify / approve live in the bar above, not twice */
    single: boolean;
    canAmend: boolean;
    onToggle: () => void;
    onCall: (id: string, name: string) => void;
    onAmend: (id: string, name: string, value: string, critical: boolean) => void;
    onConfirm: () => void;
    onAllNormal: () => void;
    onVerify: () => void;
    onApprove: () => void;
}

function SectionCard({ store, orderId, dept, s, open, busy, single, canAmend, onToggle, onCall, onAmend, onConfirm, onAllNormal, onVerify, onApprove }: CardProps) {
    const { t } = useI18n();
    useSyncExternalStore(store.subscribeAgg, () => {
        const p = store.progress(s);
        return `${p.filled}|${p.abnormal}|${p.critical}|${p.unconfirmed}`;
    });
    const pr = store.progress(s);
    const hasDefaults = s.rows.some((r) => r.kind === 'parameter' && r.default_value !== null && r.default_value !== undefined) || pr.unconfirmed > 0;
    const editing = s.can.enter && !['verified', 'approved'].includes(s.status);
    const hasPrevious = s.rows.some((r) => r.previous?.value);
    // parameters switched off for this patient leave the grid (and their heading, when nothing under it is left); they are listed under it with Undo
    const off = s.rows.filter((r) => r.kind === 'parameter' && r.not_performed);
    const shown = s.rows.filter((r, i) => {
        if (r.kind === 'parameter') return !r.not_performed;
        for (let j = i + 1; j < s.rows.length; j++) {
            const n = s.rows[j]!;
            if (n.kind === 'heading') return false;
            if (!n.not_performed) return true;
        }
        return false;
    });
    const Chevron = open ? ChevronDown : ChevronRight;

    return (
        <Card id={`sec-${s.order_item_id}`} className="scroll-mt-40 overflow-hidden" data-testid={`section-${s.test.code}`}>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-2.5">
                <button onClick={onToggle} aria-expanded={open} className="flex min-w-0 flex-1 basis-72 items-center gap-2 text-start">
                    <Chevron className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                    <span className="flex min-w-0 flex-1 items-baseline gap-x-2 max-md:flex-wrap">
                        <span className="text-[15px] font-semibold text-ink">{s.test.name}</span>
                        <span className="min-w-0 truncate text-[12px] text-ink-3">{dept}{s.test.method ? ` · ${s.test.method}` : ''}</span>
                    </span>
                </button>
                <div className="flex flex-wrap items-center gap-2">
                    {pr.critical > 0 ? <Badge tone="danger" dot>{t('lab.sheet.criticalN', { n: pr.critical })}</Badge> : null}
                    {pr.abnormal > 0 ? <Badge tone="warning">{t('lab.sheet.abnormal', { n: pr.abnormal })}</Badge> : null}
                    {s.tat_due_at && s.status !== 'approved' ? <TatBadge due={s.tat_due_at} /> : null}
                    <StatusBadge status={s.status} />
                    {!s.narrative ? <span className={cn('text-[12px] tabular-nums', pr.filled === pr.total ? 'text-ink-3' : 'font-medium text-ink-2')}>{t('lab.sheet.progress', { a: pr.filled, b: pr.total })}</span> : null}
                </div>
                {s.narrative ? (
                    <LinkButton href={`/lab/narrative/${s.order_item_id}`} size="sm" icon={<FileText className="size-4" aria-hidden />}>{t('lab.sheet.openReport')}</LinkButton>
                ) : (
                    <div className="no-print flex items-center gap-1.5">
                        {s.can.enter && pr.unconfirmed > 0 ? <Button size="sm" icon={<Check className="size-4" aria-hidden />} loading={busy === 'confirm'} onClick={onConfirm} data-testid={`confirm-${s.test.code}`}>{t('lab.sheet.confirmSection', { n: pr.unconfirmed })}</Button> : null}
                        <RowActions
                            label={`${t('lab.sheet.more')}: ${s.test.name}`}
                            actions={[
                                { key: 'normal', label: t('lab.sheet.allNormalBtn'), icon: <CheckCheck className="size-4 text-ink-3" aria-hidden />, hidden: !(editing && hasDefaults), disabled: busy !== null, onClick: onAllNormal },
                                { key: 'copy', label: t('lab.sheet.copyPrevious'), icon: <Copy className="size-4 text-ink-3" aria-hidden />, hidden: !(editing && hasPrevious), onClick: () => store.copyPrevious(s.order_item_id) },
                                { key: 'verify', label: t('lab.sheet.verifyTest'), icon: <ShieldCheck className="size-4 text-ink-3" aria-hidden />, hidden: single || !s.can.verify || s.status !== 'resulted', disabled: busy !== null, onClick: onVerify },
                                { key: 'approve', label: t('lab.sheet.approveTest'), icon: <Stamp className="size-4 text-ink-3" aria-hidden />, hidden: single || !approvable(s), disabled: busy !== null, onClick: onApprove },
                            ]}
                        />
                    </div>
                )}
            </div>
            {open && !s.narrative ? (
                <table className="w-full table-fixed border-collapse text-start">
                    <caption className="sr-only">{s.test.name}</caption>
                    <colgroup>
                        <col className="w-[44%] md:w-[30%]" /><col className="w-[32%] md:w-[16%]" /><col className="max-md:hidden md:w-[10%]" />
                        <col className="max-md:hidden md:w-[17%]" /><col className="w-[24%] md:w-[16%]" /><col className="max-md:hidden md:w-[11%]" />
                    </colgroup>
                    <thead>
                        <tr className="border-y border-line text-[12px] font-medium text-ink-3">
                            <th scope="col" className="py-1.5 ps-4 pe-2 text-start">{t('lab.col.parameter')}</th>
                            <th scope="col" className="py-1.5 ps-5 pe-2 text-start">{t('lab.col.result')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start max-md:hidden">{t('lab.col.unit')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start max-md:hidden">{t('lab.col.reference')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start">{t('lab.col.flag')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start max-md:hidden">{t('lab.col.previous')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {shown.map((row) =>
                            row.kind === 'heading' ? (
                                <tr key={row.parameter_id} className="border-t border-line bg-surface-2"><th colSpan={6} scope="colgroup" className="px-4 py-1.5 text-start text-[12px] font-semibold text-ink-2">{row.name}</th></tr>
                            ) : (
                                <ResultRow key={row.parameter_id} store={store} section={s} row={row} canAmend={canAmend} orderId={orderId} onCall={onCall} onAmend={onAmend} />
                            ),
                        )}
                    </tbody>
                </table>
            ) : null}
            {open && !s.narrative ? <NotPerformedStrip orderId={orderId} itemId={s.order_item_id} rows={off} canEdit={s.can.enter && !['verified', 'approved'].includes(s.status)} /> : null}
            {open && s.images && s.images.length > 0 ? <ImageStrip images={s.images} canEdit={s.can.enter || s.can.verify} /> : null}
        </Card>
    );
}
