import { cn } from '@/lib/cn';

export interface TabItem<K extends string> {
    key: K;
    label: string;
    count?: number;
}

interface TabsProps<K extends string> {
    items: ReadonlyArray<TabItem<K>>;
    value: K;
    onChange: (key: K) => void;
}

/** Apple-style segmented control. */
export function Tabs<K extends string>({ items, value, onChange }: TabsProps<K>) {
    return (
        <div role="tablist" className="inline-flex max-w-full gap-0.5 overflow-x-auto rounded-[10px] bg-active p-0.5">
            {items.map((t) => {
                const active = t.key === value;
                return (
                    <button
                        key={t.key}
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(t.key)}
                        className={cn(
                            'h-7 shrink-0 whitespace-nowrap rounded-lg px-3 text-[13px] font-medium transition',
                            active ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink',
                        )}
                    >
                        {t.label}
                        {t.count !== undefined ? <span className="ms-1.5 text-ink-2 tabular-nums">{t.count}</span> : null}
                    </button>
                );
            })}
        </div>
    );
}
