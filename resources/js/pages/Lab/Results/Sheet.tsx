import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore, type KeyboardEvent } from 'react';
import { flushSync } from 'react-dom';
import { router } from '@inertiajs/react';
import { Check, ChevronDown, ChevronLeft, ChevronRight, CheckCheck, ClipboardList, Copy, FileText, History, PhoneCall, Save, Send, ShieldCheck, Stamp, TriangleAlert, Sparkles } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, IconButton, LinkButton, useToast } from '@/components/ui';
import { RowActions } from '@/components/datalist/RowActions';
import { PrintHeader } from '@/components/print';
import { PriorityBadge, StatusBadge, TatBadge, useLabError } from '@/components/lab/badges';
import { ResultRow } from '@/components/lab/ResultRow';
import { PatientBanner } from '@/components/lab/PatientBanner';
import { NotPerformedStrip } from '@/components/lab/NotPerformed';
import { ImageStrip } from '@/components/lab/AnalyzerImages';
import { AmendDialog, CriticalCallDialog, type AmendTarget, type CriticalTarget } from '@/components/lab/ResultDialogs';
import { AiPanel, type AiStatus } from '@/components/ai/AiPanel';
import { IssueReport } from '@/components/lab/IssueReport';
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
    const [ai, setAi] = useState<AiStatus>('off');
    const [amend, setAmend] = useState<AmendTarget | null>(null);
    const [closed, setClosed] = useState<Record<string, boolean>>({});
    const [busy, setBusy] = useState<string | null>(null);
    const [banner, setBanner] = useState<string | null>(null);
    const gridRef = useRef<HTMLDivElement>(null);
    const focused = useRef(false);
    const [activeId, setActiveId] = useState('');
    const currentRef = useRef('');

    const sections = useMemo(() => sheet.departments.flatMap((d) => d.sections.map((s) => ({ dept: d.department, s }))), [sheet]);
    const ids = useMemo(() => sections.map(({ s }) => s.order_item_id), [sections]);
    // one test at a time. The open test sits in the address (#t=...), so a reload or a save keeps it
    const current = ids.includes(activeId) ? activeId : (ids[0] ?? '');
    const currentIdx = Math.max(0, ids.indexOf(current));
    currentRef.current = current;
    const select = useCallback((id: string) => {
        flushSync(() => {
            setActiveId(id);
            setClosed((c) => ({ ...c, [id]: false }));
        });
        window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}#t=${id}`);
        const inputs = Array.from(document.querySelectorAll<HTMLInputElement>(`#sec-${id} input[data-grid]`));
        (inputs.find((i) => i.value === '') ?? inputs[0])?.focus();
    }, []);
    useEffect(() => {
        const m = /#t=([\w-]+)/.exec(window.location.hash);
        if (m?.[1] && ids.includes(m[1])) setActiveId(m[1]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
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
    useSyncExternalStore(store.subscribeAgg, () => `${store.saveState}|${store.dirtyCount()}|${sections.reduce((n, x) => n + store.progress(x.s).filled, 0)}|${store.lastSavedAt?.getTime() ?? 0}|${store.pendingCriticalIds().length}`);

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
        const inputs = Array.from(document.getElementById(`sec-${currentRef.current}`)?.querySelectorAll<HTMLInputElement>('input[data-grid]') ?? []);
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
            if (at) {
                select(ids.find((id) => at.key.startsWith(id)) ?? currentRef.current);
                gridRef.current?.querySelector<HTMLInputElement>(`input[data-key="${at.key}"]`)?.focus();
            }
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
        const all = Array.from(el.closest('[data-testid^="section-"]')?.querySelectorAll<HTMLInputElement>('input[data-grid]') ?? []);
        const i = all.indexOf(el as HTMLInputElement);
        const next = all[i + (down ? 1 : -1)];
        if (next) next.focus();
        else if (down) {
            // last row: on to the next test that takes typing, else to Submit
            const following = ids.slice(ids.indexOf(currentRef.current) + 1).find((id) => document.querySelector(`#sec-${id} input[data-grid]`));
            if (following) select(following);
            else document.getElementById('sheet-submit')?.focus();
        }
    };
    useEffect(() => {
        const onKey = (e: globalThis.KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                void saveDraft();
            }
            // Alt + arrow: the next or the previous test
            if (e.altKey && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
                const step = (e.key === 'ArrowRight') !== (document.documentElement.dir === 'rtl') ? 1 : -1;
                const next = ids[ids.indexOf(currentRef.current) + step];
                if (next) { e.preventDefault(); select(next); }
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ids, select]);

    // draft PDF of the report that holds the open test; without the right to see reports the whole visit is shown
    const previewPdf = async () => {
        const tab = window.open('', '_blank');
        try {
            if (store.dirtyCount() > 0) await store.save('draft');
            let group = '';
            if (can('reports.view')) {
                const res = await api.get<{ data: Array<{ key: string; item_ids: string[] }> }>(`/orders/${sheet.order.id}/report-groups`);
                group = res.data.find((g) => g.item_ids.includes(currentRef.current))?.key ?? '';
            }
            const url = `/orders/${sheet.order.id}/report-preview${group ? `?group=${encodeURIComponent(group)}` : ''}`;
            if (tab) tab.location.href = url;
            else window.open(url, '_blank');
        } catch (e) {
            tab?.close();
            toast.error(err(e));
        }
    };

    const anyFilled = sections.some(({ s }) => (s.narrative ? s.status !== 'pending' : store.progress(s).filled > 0));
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
                        {ai !== 'off' && anyFilled ? <Button size="sm" variant="ghost" icon={<Sparkles className={cn('size-4', ai === 'waiting' ? 'text-warning' : ai === 'accepted' ? 'text-success' : '')} aria-hidden />} onClick={() => document.getElementById('ai-panel-title')?.scrollIntoView({ behavior: 'smooth', block: 'center' })} data-testid="sheet-ai" data-status={ai}>{t(`lab.sheet.ai.${ai}` as 'lab.sheet.ai.none')}</Button> : null}
                        {anyVerify ? <Button size="sm" variant={primary === 'verify' ? 'primary' : 'secondary'} icon={<ShieldCheck className="size-4" aria-hidden />} loading={busy === 'verify'} onClick={() => void workflow('verify')} data-testid="verify-all">{t('lab.sheet.verify')}</Button> : null}
                        {anyApprove ? <Button size="sm" variant={primary === 'approve' ? 'primary' : 'secondary'} icon={<Stamp className="size-4" aria-hidden />} loading={busy === 'approve'} onClick={() => void workflow('approve')} data-testid="approve-all">{t('lab.sheet.approve')}</Button> : null}
                        {!anyApprove && !anyVerify ? <IssueReport orderId={sheet.order.id} version={sheet.order.status} showOpen /> : null}
                        {can('reports.print') && anyFilled ? <IconButton label={t('lab.sheet.previewPdf')} icon={<FileText className="size-4" aria-hidden />} title={t('lab.sheet.previewHint')} onClick={() => void previewPdf()} data-testid="preview-pdf" /> : null}
                        <RowActions
                            label={t('lab.sheet.more')}
                            actions={[
                                { key: 'order', label: t('lab.openOrder'), icon: <ClipboardList className="size-4 text-ink-3" aria-hidden />, hidden: !can('orders.view'), href: `/orders/${sheet.order.id}` },
                                { key: 'history', label: t('lab.sheet.history'), icon: <History className="size-4 text-ink-3" aria-hidden />, href: `/lab/results?filter[order_no]=${encodeURIComponent(sheet.order.order_no)}` },
                            ]}
                        />
                    </div>
                </div>
                {sections.length > 1 ? (
                    <div className="flex min-w-0 items-center gap-1" data-testid="test-tabs">
                        <IconButton label={t('lab.sheet.prevTest')} icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} disabled={currentIdx === 0} onClick={() => select(ids[currentIdx - 1]!)} data-testid="prev-test" />
                        <div role="tablist" aria-label={t('lab.sheet.jump')} className="relative flex min-w-0 flex-1 gap-1 overflow-x-auto">
                            {sections.map(({ s }) => <TestTab key={s.order_item_id} store={store} s={s} active={s.order_item_id === current} onSelect={select} />)}
                        </div>
                        <IconButton label={t('lab.sheet.nextTest')} icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} disabled={currentIdx >= ids.length - 1} onClick={() => select(ids[currentIdx + 1]!)} data-testid="next-test" />
                    </div>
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
            {sheet.range_review && sheet.range_review.unreviewed > 0 ? <p role="status" className="no-print mb-4 flex items-center gap-2 px-1 text-[13px] text-warning" data-testid="range-review-banner"><TriangleAlert className="size-4 shrink-0" aria-hidden /><span>{t('cso.sheet.banner', { n: sheet.range_review.unreviewed })} {sheet.range_review.blocking ? t('cso.sheet.blocking') : sheet.range_review.printed === false ? null : t('cso.sheet.printNote')}</span></p> : null}

            {sheet.order_images && sheet.order_images.length > 0 ? <div className="mb-4 overflow-hidden rounded-2xl border border-line"><ImageStrip images={sheet.order_images} canEdit={can('results.enter') || can('results.verify')} testId="order-images" /></div> : null}

            <div ref={gridRef} onKeyDown={onKeyDown} className="flex flex-col gap-4" data-testid="sheet-grid">
                {sections.map(({ dept, s }) => (
                    <SectionCard
                        key={s.order_item_id} store={store} orderId={sheet.order.id} dept={dept} s={s} open={!closed[s.order_item_id]} active={s.order_item_id === current} busy={busy} single={sections.length === 1}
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

            <div className="mt-6"><AiPanel orderId={sheet.order.id} onStatus={setAi} /></div>

            <CriticalCallDialog target={critical} onClose={() => setCritical(null)} onLogged={(id) => { store.markCalled(id); reload(); }} />
            <AmendDialog target={amend} onClose={() => setAmend(null)} onDone={reload} />
        </AppLayout>
    );
}

function TestTab({ store, s, active, onSelect }: { store: SheetStore; s: SheetSection; active: boolean; onSelect: (id: string) => void }) {
    const { t } = useI18n();
    useSyncExternalStore(store.subscribeAgg, () => { const p = store.progress(s); return `${p.filled}|${p.critical}`; });
    const pr = s.narrative ? null : store.progress(s);
    return (
        <button
            type="button" role="tab" aria-selected={active} id={`tab-${s.order_item_id}`} aria-controls={`sec-${s.order_item_id}`} data-testid={`tab-${s.test.code}`} title={s.test.name}
            onClick={() => onSelect(s.order_item_id)}
            className={cn('shrink-0 rounded-lg px-3 py-1 text-[13px] font-medium whitespace-nowrap', active ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink')}
        >
            {s.test.code}
            {pr ? <span className={cn('ms-1.5 tabular-nums', pr.filled === pr.total ? 'text-success' : !active && 'text-ink-3')}>{pr.filled}/{pr.total}</span> : null}
            {pr && pr.critical > 0 ? <span className="ms-1 font-bold text-danger" aria-label={t('lab.sheet.criticalN', { n: pr.critical })}>!</span> : null}
            <span className="sr-only">{t(`lab.status.${s.status}` as 'lab.status.draft')}</span>
        </button>
    );
}

interface CardProps {
    store: SheetStore;
    orderId: string;
    dept: string;
    s: SheetSection;
    open: boolean;
    /** the chosen tab; the others stay mounted (unsaved typing survives) and print */
    active: boolean;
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

function SectionCard({ store, orderId, dept, s, open, active, busy, single, canAmend, onToggle, onCall, onAmend, onConfirm, onAllNormal, onVerify, onApprove }: CardProps) {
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
        <Card id={`sec-${s.order_item_id}`} role={single ? undefined : 'tabpanel'} aria-labelledby={single ? undefined : `tab-${s.order_item_id}`} className={cn('scroll-mt-40 overflow-hidden', !active && 'hidden print:block')} data-testid={`section-${s.test.code}`}>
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
