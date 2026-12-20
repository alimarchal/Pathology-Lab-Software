import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore, type KeyboardEvent } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Check, ChevronDown, ChevronLeft, ChevronRight, CheckCheck, Copy, Eye, FileText, FileSearch, Save, Send, ShieldCheck, Stamp } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Popover, MenuItem, useToast } from '@/components/ui';
import { PrintHeader } from '@/components/print';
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
import { SheetStore } from '@/lib/lab/sheetStore';
import type { Sheet, SheetSection } from '@/lib/lab/types';

interface Props {
    sheet: Sheet;
}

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
    const [activeId, setActiveId] = useState<string>('');
    const [busy, setBusy] = useState<string | null>(null);
    const [banner, setBanner] = useState<string | null>(null);
    const gridRef = useRef<HTMLDivElement>(null);
    const focused = useRef(false);
    const currentRef = useRef('');

    const sections = useMemo(() => sheet.departments.flatMap((d) => d.sections.map((s) => ({ dept: d.department, s }))), [sheet]);
    const ids = useMemo(() => sections.map(({ s }) => s.order_item_id), [sections]);
    // the open test: URL hash (survives save/reload), else the first test
    const current = ids.includes(activeId) ? activeId : (ids[0] ?? '');
    const currentIdx = Math.max(0, ids.indexOf(current));
    currentRef.current = current;
    const select = useCallback((id: string, focusFirst = true) => {
        setActiveId(id);
        setClosed((c) => ({ ...c, [id]: false }));
        if (typeof window !== 'undefined') window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}#t=${id}`);
        if (focusFirst) window.setTimeout(() => {
            const inputs = Array.from(document.querySelectorAll<HTMLInputElement>(`#sec-${id} input[data-grid]`));
            (inputs.find((i) => i.value === '') ?? inputs[0])?.focus();
        }, 30);
    }, []);
    useEffect(() => {
        const m = /#t=([\w-]+)/.exec(window.location.hash);
        if (m?.[1] && ids.includes(m[1])) setActiveId(m[1]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);
    const anyEnter = sections.some(({ s }) => s.can.enter && !s.narrative && !['verified', 'approved'].includes(s.status));
    const anyVerify = sections.some(({ s }) => s.can.verify && s.status === 'resulted');
    const anyApprove = sections.some(({ s }) => s.can.approve && ['resulted', 'verified'].includes(s.status));
    // ONE primary action per screen: the next step for this person (enter -> verify -> approve); the others stay secondary
    const primary: 'submit' | 'verify' | 'approve' | null = anyEnter && can('results.enter') ? 'submit' : anyVerify ? 'verify' : anyApprove ? 'approve' : null;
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
    useSyncExternalStore(store.subscribeAgg, () => `${store.saveState}|${store.dirtyCount()}|${sections.reduce((n, x) => n + store.progress(x.s).filled, 0)}|${store.lastSavedAt?.getTime() ?? 0}`);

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
        const inputs = Array.from(gridRef.current?.querySelectorAll<HTMLInputElement>(`#sec-${current} input[data-grid]`) ?? []);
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
            const msg = err(e);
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

    // proper PDF instead of printing the browser screen: PRELIMINARY draft of the report group that holds the open test
    const previewPdf = async () => {
        const tab = window.open('', '_blank');
        try {
            if (store.dirtyCount() > 0) await store.save('draft');
            let group = '';
            try {
                const res = await api.get<{ data: Array<{ key: string; item_ids: string[] }> }>(`/orders/${sheet.order.id}/report-groups`);
                group = res.data.find((g) => g.item_ids.includes(currentRef.current))?.key ?? '';
            } catch { /* no reports.view: fall back to the whole visit */ }
            const url = `/orders/${sheet.order.id}/report-preview${group ? `?group=${encodeURIComponent(group)}` : ''}`;
            if (tab) tab.location.href = url; else window.open(url, '_blank');
        } catch (e) {
            tab?.close();
            toast.error(err(e));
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
        else if (down) document.getElementById('sheet-submit')?.focus();
    };
    useEffect(() => {
        const onKey = (e: globalThis.KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                void saveDraft();
            }
            if (e.altKey && (e.key === 'ArrowRight' || e.key === 'ArrowLeft')) {
                const rtl = document.documentElement.dir === 'rtl';
                const step = (e.key === 'ArrowRight') !== rtl ? 1 : -1;
                const next = ids[Math.min(ids.length - 1, Math.max(0, ids.indexOf(currentRef.current) + step))];
                if (next) { e.preventDefault(); select(next); }
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [ids, select]);


    const p = sheet.patient;
    const anyFilled = sections.some(({ s }) => !s.narrative && store.progress(s).filled > 0) || sections.some(({ s }) => s.narrative && s.status !== 'pending');
    const saveLabel = store.saveState === 'saving' ? t('lab.sheet.saving') : store.saveState === 'error' ? t('lab.sheet.saveError') : store.dirtyCount() > 0 ? t('lab.sheet.unsaved', { n: store.dirtyCount() }) : t('lab.sheet.allSaved');

    return (
        <AppLayout title={t('lab.sheet.title', { order: sheet.order.order_no })} wide>
            <Head title={`${sheet.order.order_no} · ${p.name}`} />
            <PrintHeader title={`${t('lab.sheet.title', { order: sheet.order.order_no })} - ${p.name} (${p.mrn})`} />

            <div className="no-print sticky top-14 z-10 -mx-4 -mt-6 mb-4 border-b border-line bg-surface px-4 py-2.5 shadow-sm sm:-mx-6 sm:px-6 lg:-mx-8 lg:px-8" data-testid="sheet-bar">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <div className="min-w-0">
                        <PatientBanner name={p.name} mrn={p.mrn} dob={p.dob} sex={p.sex} age={p.age} note={p.is_pregnant ? t('lab.sheet.pregnant') : null}>
                            <PriorityBadge priority={sheet.order.priority} />
                        </PatientBanner>
                        <div className="mt-0.5 text-[13px] text-ink-3"><span className="ltr-iso">{sheet.order.order_no}</span> · {formatDate(sheet.order.ordered_at, true)} · <span aria-live="polite" data-testid="save-state">{saveLabel}</span></div>
                    </div>
                    <div className="ms-auto flex flex-wrap items-center gap-2">
                        {anyEnter ? <Button size="sm" icon={<Save className="size-4" aria-hidden />} loading={busy === 'draft'} onClick={() => void saveDraft()} data-testid="save-draft">{t('lab.sheet.saveDraft')}</Button> : null}
                        {anyEnter && can('results.enter') ? <Button id="sheet-submit" size="sm" variant={primary === 'submit' ? 'primary' : 'secondary'} icon={<Send className="size-4" aria-hidden />} loading={busy === 'submit'} onClick={() => void submit()} data-testid="submit-results">{t('lab.sheet.submit')}</Button> : null}
                        {anyVerify ? <Button size="sm" variant={primary === 'verify' ? 'primary' : 'secondary'} icon={<ShieldCheck className="size-4" aria-hidden />} loading={busy === 'verify'} onClick={() => void workflow('verify')} data-testid="verify-all">{t('lab.sheet.verify')}</Button> : null}
                        {anyApprove ? <Button size="sm" variant={primary === 'approve' ? 'primary' : 'secondary'} icon={<Stamp className="size-4" aria-hidden />} loading={busy === 'approve'} onClick={() => void workflow('approve')} data-testid="approve-all">{t('lab.sheet.approve')}</Button> : null}
                        <Popover label={t('lab.sheet.more')} align="end" role="menu" trigger={(tp) => <Button size="sm" {...tp}>{t('lab.sheet.more')}<ChevronDown className="size-4" aria-hidden /></Button>}>
                            {({ close }) => (
                                <div className="w-56 p-1">
                                    <MenuItem onClick={() => { close(); window.open(`/orders/${sheet.order.id}/report-preview`, '_blank', 'noopener'); }}>{t('lab.sheet.preview')}</MenuItem>
                                    <MenuItem onClick={() => { close(); router.visit(`/lab/results?filter[order_id]=${sheet.order.id}`); }}>{t('lab.sheet.history')}</MenuItem>
                                </div>
                            )}
                        </Popover>
                        {can('reports.print') && anyFilled ? <Button size="sm" icon={<FileSearch className="size-4" aria-hidden />} onClick={() => void previewPdf()} title={t('lab.sheet.previewHint')} data-testid="preview-pdf">{t('lab.sheet.previewPdf')}</Button> : null}
                    </div>
                </div>
                {sections.length > 1 ? (
                    <div className="relative mt-2 flex min-w-0 items-center gap-1.5" data-testid="test-tabs">
                        <Button size="sm" variant="ghost" aria-label={t('lab.sheet.prevTest')} disabled={currentIdx === 0} onClick={() => select(ids[currentIdx - 1]!)} icon={<ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />} data-testid="prev-test" />
                        <div role="tablist" aria-label={t('lab.sheet.jump')} className="relative flex min-w-0 flex-1 gap-1.5 overflow-x-auto pb-0.5">
                            {sections.map(({ s }) => <TestTab key={s.order_item_id} store={store} s={s} active={s.order_item_id === current} onSelect={select} />)}
                        </div>
                        <Button size="sm" variant="ghost" aria-label={t('lab.sheet.nextTest')} disabled={currentIdx >= ids.length - 1} onClick={() => select(ids[currentIdx + 1]!)} icon={<ChevronRight className="size-4 rtl:rotate-180" aria-hidden />} data-testid="next-test" />
                    </div>
                ) : null}
                {sheet.range_review && sheet.range_review.unreviewed > 0 ? <p role="status" className="mt-2 rounded-lg bg-warning-soft px-3 py-1.5 text-[13px] font-medium text-warning" data-testid="range-review-banner">{t('cso.sheet.banner', { n: sheet.range_review.unreviewed })} {sheet.range_review.blocking ? t('cso.sheet.blocking') : t('cso.sheet.printNote')}</p> : null}
                {openConflicts > 0 ? <p role="status" className="mt-2 rounded-lg bg-warning-soft px-3 py-1.5 text-[13px] font-medium text-warning" data-testid="conflict-banner">{t('an.conflict.N', { n: openConflicts })}</p> : null}
                {banner ? <p role="alert" className="mt-2 rounded-lg bg-danger-soft px-3 py-1.5 text-[13px] font-medium text-danger" data-testid="sheet-banner">{banner}</p> : null}
            </div>

            {sheet.order_images && sheet.order_images.length > 0 ? <div className="mb-4 overflow-hidden rounded-2xl border border-line"><ImageStrip images={sheet.order_images} canEdit={can('results.enter') || can('results.verify')} testId="order-images" /></div> : null}

            <div ref={gridRef} onKeyDown={onKeyDown} className="flex flex-col gap-4" data-testid="sheet-grid">
                {sections.map(({ dept, s }) => (
                    <SectionCard
                        key={s.order_item_id} store={store} orderId={sheet.order.id} dept={dept} s={s} open={!closed[s.order_item_id]} active={s.order_item_id === current} busy={busy}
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

function TestTab({ store, s, active, onSelect }: { store: SheetStore; s: SheetSection; active: boolean; onSelect: (id: string) => void }) {
    const { t } = useI18n();
    useSyncExternalStore(store.subscribeAgg, () => { const p = store.progress(s); return `${p.filled}|${p.abnormal}|${p.critical}`; });
    const pr = store.progress(s);
    const done = ['verified', 'approved'].includes(s.status);
    const state: 'attention' | 'done' | 'entered' | 'progress' | 'none' = pr.critical > 0 ? 'attention' : done ? 'done' : s.status === 'resulted' ? 'entered' : pr.filled > 0 ? 'progress' : 'none';
    const dot = { attention: 'bg-danger', done: 'bg-success', entered: 'bg-accent-solid', progress: 'bg-warning', none: 'border border-ink-2' }[state];
    return (
        <button
            role="tab" aria-selected={active} id={`tab-${s.order_item_id}`} aria-controls={`sec-${s.order_item_id}`} data-testid={`tab-${s.test.code}`}
            onClick={() => onSelect(s.order_item_id)}
            className={cn('relative flex shrink-0 items-center gap-2 rounded-full px-3 py-1 text-[13px] font-medium whitespace-nowrap', active ? 'bg-accent-solid text-white' : 'bg-surface-2 text-ink border border-line hover:bg-active')}
        >
            <span className={cn('size-2 rounded-full', active ? 'bg-white' : dot)} aria-hidden />
            <span>{s.test.code}</span>
            {s.narrative ? null : <span className="tabular-nums">{t('lab.sheet.tabProgress', { a: pr.filled, b: pr.total })}</span>}
            {pr.abnormal > 0 ? <span className="font-bold text-danger" aria-label={t('lab.sheet.abnormal', { n: pr.abnormal })}>!</span> : null}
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
    active: boolean;
    busy: string | null;
    canAmend: boolean;
    onToggle: () => void;
    onCall: (id: string, name: string) => void;
    onAmend: (id: string, name: string, value: string, critical: boolean) => void;
    onConfirm: () => void;
    onAllNormal: () => void;
    onVerify: () => void;
    onApprove: () => void;
}

function SectionCard({ store, orderId, dept, s, open, active, busy, canAmend, onToggle, onCall, onAmend, onConfirm, onAllNormal, onVerify, onApprove }: CardProps) {
    const { t } = useI18n();
    useSyncExternalStore(store.subscribeAgg, () => {
        const p = store.progress(s);
        return `${p.filled}|${p.abnormal}|${p.critical}|${p.unconfirmed}`;
    });
    const pr = store.progress(s);
    const hasDefaults = s.rows.some((r) => r.kind === 'parameter' && r.default_value !== null && r.default_value !== undefined) || pr.unconfirmed > 0;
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
        <Card id={`sec-${s.order_item_id}`} role="tabpanel" aria-labelledby={`tab-${s.order_item_id}`} className={cn('scroll-mt-40 overflow-hidden', !active && 'hidden print:block')} data-testid={`section-${s.test.code}`}>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                <button onClick={onToggle} aria-expanded={open} className="flex min-w-0 flex-1 items-center gap-2 text-start">
                    <Chevron className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                    <span className="min-w-0">
                        <span className="block text-[16px] font-semibold text-ink sm:truncate">{s.test.name}</span>
                        <span className="block text-[12px] text-ink-3 sm:truncate">{dept}{s.test.method ? ` · ${s.test.method}` : ''}</span>
                    </span>
                </button>
                <div className="flex flex-wrap items-center gap-2">
                    <StatusBadge status={s.status} />
                    <TatBadge due={s.tat_due_at} done={s.status === 'approved'} />
                    {!s.narrative ? <Badge tone={pr.filled === pr.total ? 'success' : 'neutral'}>{t('lab.sheet.progress', { a: pr.filled, b: pr.total })}</Badge> : null}
                    {pr.abnormal > 0 ? <Badge tone="warning">{t('lab.sheet.abnormal', { n: pr.abnormal })}</Badge> : null}
                    {pr.critical > 0 ? <Badge tone="danger" dot>{t('lab.sheet.criticalN', { n: pr.critical })}</Badge> : null}
                </div>
                {s.narrative ? (
                    <Link href={`/lab/narrative/${s.order_item_id}`} className="inline-flex h-8 items-center gap-1.5 rounded-[10px] bg-accent-solid px-3 text-[13px] font-medium text-white"><FileText className="size-4" aria-hidden />{t('lab.sheet.openReport')}</Link>
                ) : (
                    <div className="no-print flex flex-wrap items-center gap-1.5">
                        {s.can.enter && hasDefaults ? <Button size="sm" icon={<CheckCheck className="size-4" aria-hidden />} loading={busy === 'normal'} onClick={onAllNormal} data-testid={`all-normal-${s.test.code}`}>{t('lab.sheet.allNormalBtn')}</Button> : null}
                        {s.can.enter && pr.unconfirmed > 0 ? <Button size="sm" icon={<Check className="size-4" aria-hidden />} loading={busy === 'confirm'} onClick={onConfirm} data-testid={`confirm-${s.test.code}`}>{t('lab.sheet.confirmSection', { n: pr.unconfirmed })}</Button> : null}
                        {s.can.enter && hasPrevious ? <Button size="sm" icon={<Copy className="size-4" aria-hidden />} onClick={() => store.copyPrevious(s.order_item_id)} data-testid={`copy-prev-${s.test.code}`}>{t('lab.sheet.copyPrevious')}</Button> : null}
                        {s.can.verify && ['resulted'].includes(s.status) ? <Button size="sm" icon={<Eye className="size-4" aria-hidden />} loading={busy === 'verify'} onClick={onVerify}>{t('lab.sheet.verifyTest')}</Button> : null}
                        {s.can.approve && ['resulted', 'verified'].includes(s.status) ? <Button size="sm" loading={busy === 'approve'} onClick={onApprove}>{t('lab.sheet.approveTest')}</Button> : null}
                    </div>
                )}
            </div>
            {open && !s.narrative ? (
                <table className="w-full table-fixed border-collapse text-start">
                    <caption className="sr-only">{s.test.name}</caption>
                    <colgroup>
                        <col className="w-[44%] md:w-[30%]" /><col className="w-[34%] md:w-[18%]" /><col className="w-[22%] md:w-[14%]" />
                        <col className="max-md:hidden md:w-[11%]" /><col className="max-md:hidden md:w-[16%]" /><col className="max-md:hidden md:w-[11%]" />
                    </colgroup>
                    <thead>
                        <tr className="border-y border-line bg-surface-2 text-[12px] font-semibold tracking-wide text-ink-2 uppercase">
                            <th scope="col" className="px-3 py-1.5 text-start">{t('lab.col.parameter')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start">{t('lab.col.result')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start">{t('lab.col.flag')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start max-md:hidden">{t('lab.col.unit')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start max-md:hidden">{t('lab.col.reference')}</th>
                            <th scope="col" className="px-2 py-1.5 text-start max-md:hidden">{t('lab.col.previous')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {shown.map((row) =>
                            row.kind === 'heading' ? (
                                <tr key={row.parameter_id} className="border-t border-line bg-surface-2"><th colSpan={6} scope="colgroup" className="px-3 py-2 text-start text-[13px] font-semibold text-ink-2">{row.name}</th></tr>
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
