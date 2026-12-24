import type { ReactNode } from 'react';
import { Checkbox, Input, MultiSelect, Select } from '@/components/ui';
import { AsyncSelect, type AsyncOption } from '@/components/form/AsyncSelect';
import { DateField } from '@/components/form/inputs';
import { useI18n } from '@/lib/i18n';
import type { FilterDef } from '@/components/datalist/types';
import { shiftDay, today } from '@/lib/appointments';
import { cn } from '@/lib/cn';

export type Draft = Record<string, string>;
export type LabelMap = Record<string, AsyncOption>;

interface Props {
    defs: ReadonlyArray<FilterDef>;
    draft: Draft;
    onChange: (next: Draft) => void;
    /** Async-select labels keyed by def key (the URL only holds ids). */
    labels: LabelMap;
    onLabel: (defKey: string, option: AsyncOption | null) => void;
    idPrefix: string;
}

/** Two boxes under one heading, two columns wide so that they sit side by side; `aside` holds the quick ranges. */
function Range({ id, label, aside, children }: { id: string; label: string; aside?: ReactNode; children: ReactNode }) {
    return (
        <div role="group" aria-labelledby={`${id}-label`} className="flex min-w-0 flex-col gap-1.5 rounded-xl bg-surface/60 p-3 ring-1 ring-line sm:col-span-2">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                <span id={`${id}-label`} className="text-[13px] font-semibold text-ink">{label}</span>
                {aside}
            </div>
            <div className="grid grid-cols-2 gap-2 max-[380px]:grid-cols-1">{children}</div>
        </div>
    );
}

/** Today / This week / This month: one press fills both dates, a second press empties them. */
function Presets({ from, to, onPick }: { from: string; to: string; onPick: (from: string, to: string) => void }) {
    const { t } = useI18n();
    const now = today();
    const monday = shiftDay(now, -((new Date(`${now}T00:00:00`).getDay() + 6) % 7));
    const ranges = [
        { key: 'filters.today', from: now, to: now },
        { key: 'filters.week', from: monday, to: now },
        { key: 'filters.month', from: `${now.slice(0, 8)}01`, to: now },
    ] as const;
    return (
        <div className="flex flex-wrap gap-1.5">
            {ranges.map((r) => {
                const on = r.from === from && r.to === to;
                return (
                    <button key={r.key} type="button" aria-pressed={on} onClick={() => (on ? onPick('', '') : onPick(r.from, r.to))}
                        className={cn('h-7 rounded-full px-2.5 text-[12px] font-medium whitespace-nowrap transition max-md:h-9 max-md:px-3', on ? 'bg-accent-solid text-white' : 'bg-active text-ink-2 hover:text-ink')}>
                        {t(r.key)}
                    </button>
                );
            })}
        </div>
    );
}

/** Renders every filter field type. Values live in a flat `{ key: "serialised" }` draft that maps 1:1 onto `filter[key]`. */
export function FilterFields({ defs, draft, onChange, labels, onLabel, idPrefix }: Props) {
    const { t } = useI18n();
    const set = (key: string, value: string) => {
        const next = { ...draft };
        if (value === '') delete next[key];
        else next[key] = value;
        onChange(next);
    };
    const setPair = (a: string, av: string, b: string, bv: string) => {
        const next = { ...draft, [a]: av, [b]: bv };
        if (av === '') delete next[a];
        if (bv === '') delete next[b];
        onChange(next);
    };

    return (
        <div className="grid grid-cols-1 items-start gap-x-4 gap-y-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            {defs.map((def) => {
                const id = `${idPrefix}-${def.key}`;
                switch (def.type) {
                    case 'text':
                        return <Input key={def.key} id={id} label={def.label} placeholder={def.placeholder} value={draft[def.key] ?? ''} onChange={(e) => set(def.key, e.target.value)} />;
                    case 'select':
                        return <Select key={def.key} id={id} label={def.label} value={draft[def.key] ?? ''} onChange={(e) => set(def.key, e.target.value)} options={[{ value: '', label: t('filters.any') }, ...def.options]} />;
                    case 'multiselect':
                        return (
                            <MultiSelect key={def.key} id={id} label={def.label} options={def.options} placeholder={t('filters.any')}
                                value={(draft[def.key] ?? '').split(',').filter(Boolean)} onChange={(v) => set(def.key, v.join(','))} />
                        );
                    case 'dateRange': {
                        const from = draft[def.fromKey] ?? '';
                        const to = draft[def.toKey] ?? '';
                        return (
                            <Range key={def.key} id={id} label={def.label} aside={<Presets from={from} to={to} onPick={(f, l) => setPair(def.fromKey, f, def.toKey, l)} />}>
                                <DateField id={`${id}-from`} label={t('filters.from')} aria-label={`${def.label} · ${t('filters.from')}`} value={from} onChange={(v) => set(def.fromKey, v)} max={to || undefined} />
                                <DateField id={`${id}-to`} label={t('filters.to')} aria-label={`${def.label} · ${t('filters.to')}`} value={to} onChange={(v) => set(def.toKey, v)} min={from || undefined} />
                            </Range>
                        );
                    }
                    case 'numberRange':
                        return (
                            <Range key={def.key} id={id} label={def.label}>
                                <Input id={`${id}-min`} label={t('filters.min')} aria-label={`${def.label} · ${t('filters.min')}`} type="number" inputMode="decimal" step={def.step ?? 1} value={draft[def.minKey] ?? ''} onChange={(e) => set(def.minKey, e.target.value)} />
                                <Input id={`${id}-max`} label={t('filters.max')} aria-label={`${def.label} · ${t('filters.max')}`} type="number" inputMode="decimal" step={def.step ?? 1} value={draft[def.maxKey] ?? ''} onChange={(e) => set(def.maxKey, e.target.value)} />
                            </Range>
                        );
                    case 'boolean':
                        return (
                            <div key={def.key} className="flex items-end pb-2">
                                <Checkbox id={id} label={def.label} checked={draft[def.key] === '1'} onChange={(e) => set(def.key, e.target.checked ? '1' : '')} />
                            </div>
                        );
                    case 'async':
                        return (
                            <AsyncSelect
                                key={def.key}
                                id={id}
                                label={def.label}
                                loader={def.loader}
                                placeholder={def.placeholder}
                                value={draft[def.key] ? (labels[def.key] ?? { value: draft[def.key] ?? '', label: draft[def.key] ?? '' }) : null}
                                onChange={(o) => {
                                    onLabel(def.key, o);
                                    set(def.key, o?.value ?? '');
                                }}
                            />
                        );
                }
            })}
        </div>
    );
}
