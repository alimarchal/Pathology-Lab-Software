import { Checkbox, Input, Select } from '@/components/ui';
import { AsyncSelect, type AsyncOption } from '@/components/form/AsyncSelect';
import { DateField } from '@/components/form/inputs';
import { useI18n } from '@/lib/i18n';
import type { FilterDef } from '@/components/datalist/types';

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

/** Renders every filter field type. Values live in a flat `{ key: "serialised" }` draft that maps 1:1 onto `filter[key]`. */
export function FilterFields({ defs, draft, onChange, labels, onLabel, idPrefix }: Props) {
    const { t } = useI18n();
    const set = (key: string, value: string) => {
        const next = { ...draft };
        if (value === '') delete next[key];
        else next[key] = value;
        onChange(next);
    };

    return (
        <div className="grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
            {defs.map((def) => {
                const id = `${idPrefix}-${def.key}`;
                switch (def.type) {
                    case 'text':
                        return <Input key={def.key} id={id} label={def.label} placeholder={def.placeholder} value={draft[def.key] ?? ''} onChange={(e) => set(def.key, e.target.value)} />;
                    case 'select':
                        return <Select key={def.key} id={id} label={def.label} value={draft[def.key] ?? ''} onChange={(e) => set(def.key, e.target.value)} options={[{ value: '', label: t('filters.any') }, ...def.options]} />;
                    case 'multiselect': {
                        const chosen = new Set((draft[def.key] ?? '').split(',').filter(Boolean));
                        return (
                            <fieldset key={def.key} className="min-w-0">
                                <legend className="mb-1.5 text-[13px] font-medium text-ink-2">{def.label}</legend>
                                <div className="flex max-h-32 flex-col gap-1 overflow-auto rounded-[10px] p-2 shadow-[0_0_0_1px_var(--border-strong)]">
                                    {def.options.map((o) => (
                                        <Checkbox
                                            key={o.value}
                                            label={o.label}
                                            checked={chosen.has(o.value)}
                                            onChange={(e) => {
                                                const next = new Set(chosen);
                                                if (e.target.checked) next.add(o.value);
                                                else next.delete(o.value);
                                                set(def.key, [...next].join(','));
                                            }}
                                        />
                                    ))}
                                </div>
                            </fieldset>
                        );
                    }
                    case 'dateRange':
                        return (
                            <fieldset key={def.key} className="grid min-w-0 grid-cols-2 gap-2 sm:col-span-2 lg:col-span-1 xl:col-span-2">
                                <legend className="sr-only">{def.label}</legend>
                                <DateField id={`${id}-from`} label={`${def.label} · ${t('filters.from')}`} value={draft[def.fromKey] ?? ''} onChange={(v) => set(def.fromKey, v)} max={draft[def.toKey] || undefined} />
                                <DateField id={`${id}-to`} label={`${def.label} · ${t('filters.to')}`} value={draft[def.toKey] ?? ''} onChange={(v) => set(def.toKey, v)} min={draft[def.fromKey] || undefined} />
                            </fieldset>
                        );
                    case 'numberRange':
                        return (
                            <fieldset key={def.key} className="grid min-w-0 grid-cols-2 gap-2">
                                <legend className="sr-only">{def.label}</legend>
                                <Input id={`${id}-min`} label={`${def.label} · ${t('filters.min')}`} type="number" inputMode="decimal" step={def.step ?? 1} value={draft[def.minKey] ?? ''} onChange={(e) => set(def.minKey, e.target.value)} />
                                <Input id={`${id}-max`} label={`${def.label} · ${t('filters.max')}`} type="number" inputMode="decimal" step={def.step ?? 1} value={draft[def.maxKey] ?? ''} onChange={(e) => set(def.maxKey, e.target.value)} />
                            </fieldset>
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
