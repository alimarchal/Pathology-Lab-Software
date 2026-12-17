import { Checkbox } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import type { CatalogueGroup } from '@/types/access';

export const humanise = (s: string) => s.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());

/**
 * Grouped permission checklist. Each group is a collapsible block with a "select all" box; the permissions inside wrap into as many
 * columns as fit, so it never scrolls sideways at any desktop width or zoom.
 */
export function PermissionChecklist({ catalogue, selected, onChange, disabled, locked = [] }: { catalogue: CatalogueGroup[]; selected: ReadonlySet<string>; onChange: (next: Set<string>) => void; disabled?: boolean; locked?: string[] }) {
    const { t } = useI18n();
    const toggle = (names: string[], on: boolean) => {
        const next = new Set(selected);
        for (const n of names) on ? next.add(n) : next.delete(n);
        onChange(next);
    };
    return (
        <div className="flex flex-col gap-2">
            {catalogue.map((g) => {
                const names = g.permissions.map((p) => p.name);
                const count = names.filter((n) => selected.has(n)).length;
                return (
                    <details key={g.group} className="group rounded-xl bg-active/60 open:bg-active/40">
                        <summary className="flex cursor-pointer list-none flex-wrap items-center justify-between gap-2 rounded-xl px-4 py-2.5 text-sm font-medium text-ink hover:bg-hover">
                            <span>{g.label}{g.module ? <span className="ms-2 text-[12px] font-normal text-ink-2">{g.module}</span> : null}</span>
                            <span className="text-[13px] font-normal tabular-nums text-ink-2">{t('ad.acc.nOf', { n: count, total: names.length })}</span>
                        </summary>
                        <div className="px-4 pb-3">
                            {!disabled ? <div className="mb-2"><Checkbox label={t('ad.acc.selectAll')} checked={count === names.length} onChange={(e) => toggle(names, e.target.checked)} /></div> : null}
                            <ul className="grid grid-cols-[repeat(auto-fill,minmax(14rem,1fr))] gap-x-4 gap-y-1">
                                {g.permissions.map((p) => (
                                    <li key={p.name}><Checkbox label={humanise(p.action)} checked={selected.has(p.name)} disabled={disabled || locked.includes(p.name)} onChange={(e) => toggle([p.name], e.target.checked)} /></li>
                                ))}
                            </ul>
                        </div>
                    </details>
                );
            })}
        </div>
    );
}
