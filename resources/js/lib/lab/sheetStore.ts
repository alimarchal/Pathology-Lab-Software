import { api, HttpError } from '@/lib/http';
import { clientFlag, isCritical } from '@/lib/lab/flags';
import type { Flag, LiveValue, Sheet, SheetRow, SheetSection } from '@/lib/lab/types';

/** Everything the grid needs to draw one parameter row. A new object is created only when THIS row changes (keeps 100-row sheets instant). */
export interface RowState {
    key: string;
    value: string;
    dirty: boolean;
    flag: Flag;
    borderline: boolean;
    critical: boolean;
    deltaPercent: number | null;
    deltaFlag: boolean;
    calculated: boolean;
    resultId: string | null;
    status: string | null;
    isDefault: boolean;
    called: boolean;
    source: string | null;
    error: string | null;
}

export const rowKey = (itemId: string, parameterId: string): string => `${itemId}:${parameterId}`;

type Listener = () => void;
export type SaveState = 'idle' | 'dirty' | 'saving' | 'saved' | 'error';

interface Meta {
    itemId: string;
    row: SheetRow;
    section: SheetSection;
}

/**
 * External store for the result sheet. Rows subscribe to their own key so typing in one cell re-renders one row; aggregate
 * listeners (progress counters, save state) get a cheap notification. Live evaluation (server: calculated rows, delta) is debounced,
 * autosave of drafts runs on its own timer, and a stale response never overwrites a newer keystroke.
 */
export class SheetStore {
    private rows = new Map<string, RowState>();
    private meta = new Map<string, Meta>();
    private perKey = new Map<string, Set<Listener>>();
    private agg = new Set<Listener>();
    private evalTimer: number | undefined;
    private saveTimer: number | undefined;
    private evalSeq = 0;
    private inflight = false;
    saveState: SaveState = 'idle';
    lastSavedAt: Date | null = null;
    lastError: string | null = null;
    onCritical: ((resultIds: string[]) => void) | null = null;
    private evalDirtyItems = new Set<string>();

    constructor(private orderId: string, sheet: Sheet) {
        this.load(sheet);
    }

    /** (Re)build from server data. Unsaved edits survive a reload of the same sheet. */
    load(sheet: Sheet): void {
        const keep = new Map<string, RowState>();
        for (const [k, r] of this.rows) if (r.dirty) keep.set(k, r);
        this.rows.clear();
        this.meta.clear();
        for (const d of sheet.departments)
            for (const s of d.sections)
                for (const row of s.rows) {
                    if (row.kind !== 'parameter' || row.not_performed) continue; // switched off: not counted, not saved, not required
                    const key = rowKey(s.order_item_id, row.parameter_id);
                    this.meta.set(key, { itemId: s.order_item_id, row, section: s });
                    const r = row.result;
                    const value = r?.value ?? row.default_value ?? '';
                    const base: RowState = {
                        key, value, dirty: false, flag: r?.flag ?? null, borderline: r?.borderline ?? false, critical: r?.critical ?? false,
                        deltaPercent: r?.delta_percent ?? null, deltaFlag: r?.delta_flag ?? false, calculated: Boolean(row.is_calculated),
                        resultId: r?.id ?? null, status: r?.status ?? null, isDefault: Boolean(r?.is_default && r.status === 'draft'),
                        called: r?.critical_called ?? false, source: r?.source ?? null, error: null,
                    };
                    const kept = keep.get(key);
                    this.rows.set(key, kept ? { ...base, value: kept.value, dirty: true, flag: kept.flag, borderline: kept.borderline } : base);
                }
        this.emitAll();
    }

    // ---- subscription (useSyncExternalStore)
    subscribe = (key: string) => (cb: Listener) => {
        let set = this.perKey.get(key);
        if (!set) this.perKey.set(key, (set = new Set()));
        set.add(cb);
        return () => set.delete(cb);
    };
    subscribeAgg = (cb: Listener): (() => void) => {
        this.agg.add(cb);
        return () => this.agg.delete(cb);
    };
    get = (key: string): RowState | undefined => this.rows.get(key);
    private emit(key: string): void {
        this.perKey.get(key)?.forEach((l) => l());
        this.agg.forEach((l) => l());
    }
    private emitAll(): void {
        for (const set of this.perKey.values()) set.forEach((l) => l());
        this.agg.forEach((l) => l());
    }
    private patch(key: string, p: Partial<RowState>): void {
        const r = this.rows.get(key);
        if (!r) return;
        this.rows.set(key, { ...r, ...p });
        this.emit(key);
    }
    private setSave(state: SaveState, error: string | null = null): void {
        this.saveState = state;
        this.lastError = error;
        if (state === 'saved') this.lastSavedAt = new Date();
        this.agg.forEach((l) => l());
    }

    // ---- editing
    editable(key: string): boolean {
        const m = this.meta.get(key);
        return Boolean(m?.row.editable && !m.row.is_calculated);
    }

    setValue(key: string, value: string): void {
        const m = this.meta.get(key);
        const r = this.rows.get(key);
        if (!m || !r || r.value === value) return;
        const numeric = m.row.result_type === 'numeric';
        const f = numeric ? clientFlag(value, m.row.reference) : { flag: null as Flag, borderline: false };
        this.rows.set(key, { ...r, value, dirty: true, isDefault: false, flag: numeric ? f.flag : null, borderline: f.borderline, critical: isCritical(f.flag), error: null });
        this.emit(key);
        this.evalDirtyItems.add(m.itemId);
        this.queueEval();
        this.queueSave();
        if (this.saveState !== 'saving') this.setSave('dirty');
    }

    /** Resolve typed text to an option by unique prefix ("neg" -> "Negative"). */
    resolveOption(key: string): void {
        const m = this.meta.get(key);
        const r = this.rows.get(key);
        if (!m?.row.options || !r || r.value.trim() === '') return;
        const typed = r.value.trim().toLowerCase();
        const exact = m.row.options.find((o) => o.label.toLowerCase() === typed);
        const hits = exact ? [exact] : m.row.options.filter((o) => o.label.toLowerCase().startsWith(typed));
        if (hits.length === 1 && hits[0] && hits[0].label !== r.value) this.setValue(key, hits[0].label);
    }

    /** Fill every empty editable numeric/qualitative cell of a section from the previous result. */
    copyPrevious(itemId: string): number {
        let n = 0;
        for (const [key, m] of this.meta) {
            if (m.itemId !== itemId || !m.row.editable || m.row.is_calculated) continue;
            const r = this.rows.get(key);
            const prev = m.row.previous?.value;
            if (r && r.value === '' && prev) {
                this.setValue(key, prev);
                n++;
            }
        }
        return n;
    }

    keysOf(section: SheetSection): string[] {
        return section.rows.filter((r) => r.kind === 'parameter' && !r.not_performed).map((r) => rowKey(section.order_item_id, r.parameter_id));
    }

    progress(section: SheetSection): { filled: number; total: number; abnormal: number; critical: number; unconfirmed: number } {
        let filled = 0, total = 0, abnormal = 0, critical = 0, unconfirmed = 0;
        for (const key of this.keysOf(section)) {
            const r = this.rows.get(key);
            if (!r) continue;
            total++;
            if (r.value.trim() !== '') filled++;
            if (r.flag && r.flag !== 'normal') abnormal++;
            if (r.critical) critical++;
            if (r.isDefault) unconfirmed++;
        }
        return { filled, total, abnormal, critical, unconfirmed };
    }

    /** Typed or changed values of a section that were not handed over yet (unsaved, or saved as draft). Unconfirmed defaults do not count. */
    unsubmitted(section: SheetSection): boolean {
        return this.keysOf(section).some((key) => {
            const r = this.rows.get(key);
            return Boolean(r && !r.calculated && !r.isDefault && (r.dirty || (r.status === 'draft' && r.value.trim() !== '')));
        });
    }

    pendingCriticalIds(): string[] {
        const out: string[] = [];
        for (const r of this.rows.values()) if (r.critical && r.resultId && !r.called && r.status !== 'approved') out.push(r.resultId);
        return out;
    }

    markCalled(resultId: string): void {
        for (const [k, r] of this.rows) if (r.resultId === resultId) this.patch(k, { called: true });
    }

    // ---- live evaluation (calculated rows, delta)
    private queueEval(): void {
        window.clearTimeout(this.evalTimer);
        this.evalTimer = window.setTimeout(() => void this.evaluate(), 350);
    }

    private async evaluate(): Promise<void> {
        const items = [...this.evalDirtyItems];
        this.evalDirtyItems.clear();
        if (items.length === 0) return;
        const inputs: Record<string, Record<string, string | null>> = {};
        for (const itemId of items) {
            const obj: Record<string, string | null> = {};
            for (const [key, m] of this.meta) {
                if (m.itemId !== itemId || m.row.is_calculated) continue;
                const r = this.rows.get(key);
                if (r && r.value.trim() !== '' && !r.isDefault) obj[m.row.parameter_id] = r.value;
            }
            inputs[itemId] = obj;
        }
        const seq = ++this.evalSeq;
        try {
            const res = await api.post<{ data: { values: Record<string, Record<string, LiveValue>> } }>(`/lab/orders/${this.orderId}/results/evaluate`, { inputs });
            if (seq !== this.evalSeq) return; // a newer evaluation is on its way
            for (const [itemId, params] of Object.entries(res.data.values)) {
                for (const [pid, live] of Object.entries(params)) {
                    const key = rowKey(itemId, pid);
                    const r = this.rows.get(key);
                    const m = this.meta.get(key);
                    if (!r || !m) continue;
                    const typing = m.row.is_calculated ? false : r.dirty && r.value !== (live.value ?? '');
                    if (typing && !m.row.is_calculated) {
                        this.patch(key, { flag: live.flag ?? r.flag, borderline: live.borderline, critical: live.critical, deltaPercent: live.delta_percent, deltaFlag: live.delta_flag });
                    } else {
                        this.patch(key, { value: m.row.is_calculated ? (live.value ?? '') : r.value, flag: live.flag, borderline: live.borderline, critical: live.critical, deltaPercent: live.delta_percent, deltaFlag: live.delta_flag, calculated: live.calculated });
                    }
                }
            }
        } catch {
            /* live preview is best effort: the save path validates again */
        }
    }

    // ---- saving
    private queueSave(): void {
        window.clearTimeout(this.saveTimer);
        this.saveTimer = window.setTimeout(() => void this.save('draft'), 2500);
    }

    dirtyCount(): number {
        let n = 0;
        for (const r of this.rows.values()) if (r.dirty) n++;
        return n;
    }

    /**
     * Persist. `draft` = autosave of edited cells only. `enter` = hand the sheet over for verification: every non-default value of the sections the user may enter
     * (unconfirmed defaults are NOT submitted, they need "Confirm section").
     * Returns critical result ids reported by the server.
     */
    async save(mode: 'draft' | 'enter', onlySection?: string): Promise<string[]> {
        window.clearTimeout(this.saveTimer);
        if (this.inflight) {
            this.saveTimer = window.setTimeout(() => void this.save(mode, onlySection), 400);
            return [];
        }
        const entries: Array<{ order_item_id: string; parameter_id: string; value: string | null }> = [];
        const sent = new Map<string, string>();
        for (const [key, r] of this.rows) {
            const m = this.meta.get(key);
            if (!m || !m.row.editable || m.row.is_calculated || !m.section.can.enter) continue;
            if (onlySection && m.itemId !== onlySection) continue;
            const wanted = mode === 'enter' ? !r.isDefault && (r.value.trim() !== '' || r.dirty) : r.dirty;
            if (!wanted) continue;
            entries.push({ order_item_id: m.itemId, parameter_id: m.row.parameter_id, value: r.value.trim() === '' ? null : r.value });
            sent.set(key, r.value);
        }
        if (entries.length === 0) {
            if (this.saveState === 'dirty') this.setSave('idle');
            return [];
        }
        this.inflight = true;
        this.setSave('saving');
        try {
            const res = await api.post<{ data: { saved: number; results: Array<{ id: string; order_item_id: string; parameter_id: string; status: string; flag: Flag; critical: boolean; delta_flag: boolean; value: string | null }> } }>(
                `/lab/orders/${this.orderId}/results`,
                { mode, entries },
            );
            const critical: string[] = [];
            for (const x of res.data.results) {
                const key = rowKey(x.order_item_id, x.parameter_id);
                const cur = this.rows.get(key);
                if (!cur) continue;
                const unchanged = sent.get(key) === cur.value || this.meta.get(key)?.row.is_calculated;
                this.patch(key, { resultId: x.id, status: x.status, critical: x.critical, flag: x.flag, deltaFlag: x.delta_flag, ...(unchanged ? { dirty: false } : {}), ...(this.meta.get(key)?.row.is_calculated ? { value: x.value ?? cur.value, calculated: true } : {}) });
                if (x.critical && mode === 'enter' && !cur.called) critical.push(x.id);
            }
            for (const [key, v] of sent) {
                const cur = this.rows.get(key);
                if (cur && cur.value === v) this.patch(key, { dirty: false });
            }
            this.setSave(this.dirtyCount() > 0 ? 'dirty' : 'saved');
            if (critical.length) this.onCritical?.(critical);
            return critical;
        } catch (e) {
            const msg = e instanceof HttpError ? e.message : 'Network error';
            if (e instanceof HttpError && e.reason === 'invalid_number') this.setSave('error', msg);
            else this.setSave('error', msg);
            throw e;
        } finally {
            this.inflight = false;
        }
    }

    dispose(): void {
        window.clearTimeout(this.evalTimer);
        window.clearTimeout(this.saveTimer);
    }
}
