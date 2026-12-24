import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { AlertTriangle, Check, Plus, Search, Star } from 'lucide-react';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { useMoney } from '@/lib/counter';
import { readJson, writeJson } from '@/lib/storage';
import { cn } from '@/lib/cn';
import type { CatalogItem, DepartmentRef } from '@/types/counter';

interface Props {
    /** `type:id` of items already in the basket. */
    selected: ReadonlySet<string>;
    onAdd: (item: CatalogItem) => void;
    priceListId: string | null;
    patientSex: string | null;
    userId: string;
    /** Enter on the empty, untouched search box: the basket is complete, move on (New order goes to the payment). */
    onDone?: () => void;
}

type Chip = 'all' | 'fav' | 'popular' | 'packages' | string;
const key = (i: { type: string; id: string }) => `${i.type}:${i.id}`;

/** Test / package search for the counter: type to filter (code, name, alias), Enter adds the highlighted row, arrows move, chips narrow by department, star = favourite. */
export function TestPicker({ selected, onAdd, priceListId, patientSex, userId, onDone }: Props) {
    const { t } = useI18n();
    const money = useMoney();
    const listId = useId();
    const [q, setQ] = useState('');
    const [chip, setChip] = useState<Chip>('all');
    const [items, setItems] = useState<CatalogItem[]>([]);
    const [departments, setDepartments] = useState<DepartmentRef[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(false);
    const [active, setActive] = useState(0);
    const [moreDepts, setMoreDepts] = useState(false);
    const [favs, setFavs] = useState<string[]>(() => readJson<string[]>(`fav-tests:${userId}`, []));
    const [popular, setPopular] = useState<string[]>([]);
    const input = useRef<HTMLInputElement>(null);
    // the query the visible rows belong to: Enter pressed while the list is still catching up waits for it instead of adding a stale row
    const [shownFor, setShownFor] = useState('');
    const pendingEnter = useRef(false);
    // arrow keys used since the last typing/adding: Enter then means "add this row", never "done"
    const moved = useRef(false);
    const addRef = useRef<(i: CatalogItem | undefined) => void>(() => undefined);

    useEffect(() => {
        api.get<{ data: string[] }>('/lab/lookup/popular').then((r) => setPopular(r.data)).catch(() => undefined);
    }, []);

    useEffect(() => {
        const ac = new AbortController();
        const timer = window.setTimeout(() => {
            setLoading(true);
            setError(false);
            const query: Record<string, string> = { limit: '40' };
            if (q.trim()) query.q = q.trim();
            if (priceListId) query.price_list_id = priceListId;
            if (chip === 'fav') query.ids = favs.map((f) => f.split(':')[1] ?? '').join(',') || 'none';
            else if (chip === 'popular') query.ids = popular.join(',') || 'none';
            else if (chip === 'packages') query.kind = 'package';
            else if (chip !== 'all') query.department_id = chip;
            api.get<{ data: CatalogItem[]; departments: DepartmentRef[] }>('/lab/lookup/catalog', query, ac.signal)
                .then((r) => {
                    setItems(r.data);
                    setShownFor(q.trim());
                    if (r.departments.length) setDepartments(r.departments);
                    setActive(0);
                    if (pendingEnter.current) {
                        pendingEnter.current = false;
                        addRef.current(r.data.find((i) => !blockedRef.current(i)));
                    }
                })
                .catch((e) => {
                    if ((e as Error).name !== 'AbortError') setError(true);
                })
                .finally(() => setLoading(false));
        }, q ? 180 : 0);
        return () => {
            window.clearTimeout(timer);
            ac.abort();
        };
    }, [q, chip, priceListId, favs, popular]);

    const toggleFav = (item: CatalogItem) => {
        const k = key(item);
        const next = favs.includes(k) ? favs.filter((f) => f !== k) : [...favs, k];
        setFavs(next);
        writeJson(`fav-tests:${userId}`, next);
    };

    const blocked = (i: CatalogItem) => patientSex !== null && i.sex !== 'any' && i.sex !== patientSex;
    const blockedRef = useRef(blocked);
    blockedRef.current = blocked;
    const visible = useMemo(() => items, [items]);

    const add = (i: CatalogItem | undefined) => {
        if (!i || blocked(i) || selected.has(key(i))) return;
        onAdd(i);
        moved.current = false;
        setQ('');
        input.current?.focus();
    };
    addRef.current = add;

    const base: Array<{ id: Chip; label: string }> = [
        { id: 'all', label: t('cn.picker.all') },
        { id: 'fav', label: favs.length > 0 ? `${t('cn.picker.fav')} (${favs.length})` : t('cn.picker.fav') },
        { id: 'popular', label: t('cn.picker.popular') },
        { id: 'packages', label: t('cn.picker.packages') },
    ];
    // progressive disclosure: the departments sit behind "More" (the active one stays visible)
    const deptChips = departments.map((d) => ({ id: d.id, label: d.name }));
    const shownDepts = moreDepts ? deptChips : deptChips.filter((d) => d.id === chip);
    const hiddenCount = deptChips.length - shownDepts.length;
    const chips = [...base, ...shownDepts];

    return (
        <div className="flex flex-col gap-3">
            <div className="relative">
                <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                <input
                    ref={input}
                    data-testid="test-search"
                    type="search"
                    aria-controls={listId}
                    aria-label={t('cn.picker.search')}
                    placeholder={t('cn.picker.placeholder')}
                    value={q}
                    autoComplete="off"
                    onChange={(e) => { pendingEnter.current = false; moved.current = false; setQ(e.target.value); }}
                    onKeyDown={(e) => {
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            moved.current = true;
                            setActive((a) => Math.min(a + 1, visible.length - 1));
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            moved.current = true;
                            setActive((a) => Math.max(a - 1, 0));
                        } else if (e.key === 'Enter') {
                            e.preventDefault();
                            if (onDone && q.trim() === '' && !moved.current) onDone();
                            else if (q.trim() !== shownFor || loading) pendingEnter.current = q.trim() !== '';
                            else add(visible[active]);
                        } else if (e.key === 'Escape') setQ('');
                    }}
                    className="h-11 w-full rounded-[10px] bg-surface ps-10 pe-3 text-[15px] text-ink shadow-[0_0_0_1px_var(--border-strong)] placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]"
                />
            </div>
            <div className="flex flex-wrap gap-1.5" role="group" aria-label={t('cn.picker.filter')}>
                {chips.map((c) => (
                    <button
                        key={c.id}
                        type="button"
                        aria-pressed={chip === c.id}
                        onClick={() => setChip(c.id)}
                        className={cn('h-8 rounded-full px-3 text-[13px] font-medium transition', chip === c.id ? 'bg-accent-soft text-accent' : 'bg-active text-ink-2 hover:text-ink')}
                    >
                        {c.label}
                    </button>
                ))}
                {hiddenCount > 0 || moreDepts ? (
                    <button type="button" aria-expanded={moreDepts} onClick={() => setMoreDepts((m) => !m)} className="h-8 rounded-full px-3 text-[13px] font-medium text-accent hover:bg-hover" data-testid="picker-more">
                        {moreDepts ? t('cn.picker.less') : t('cn.picker.more', { n: hiddenCount })}
                    </button>
                ) : null}
            </div>
            <div id={listId} role="group" aria-label={t('cn.picker.results')} aria-busy={loading} className="relative -mx-2 max-h-[22rem] overflow-y-auto" data-testid="picker-results">
                {error ? <p className="p-4 text-[14px] text-danger">{t('common.loadError')}</p> : null}
                {!error && !loading && visible.length === 0 ? <p className="p-4 text-[14px] text-ink-2">{chip === 'fav' ? t('cn.picker.noFav') : t('cn.picker.none')}</p> : null}
                {visible.map((i, idx) => {
                    const on = selected.has(key(i));
                    const bad = blocked(i);
                    return (
                        <div
                            key={key(i)}
                            data-active={idx === active || undefined}
                            className={cn('flex items-center gap-2 rounded-lg px-2 py-1.5', idx === active && 'bg-hover', bad && 'opacity-50')}
                            // a real movement only: the list also changes under a resting mouse, and Enter must then still add the best match
                            onMouseMove={(e) => { if (e.movementX !== 0 || e.movementY !== 0) setActive(idx); }}
                        >
                            <button type="button" tabIndex={-1} aria-label={favs.includes(key(i)) ? t('cn.picker.unfav', { name: i.name }) : t('cn.picker.favAdd', { name: i.name })} onClick={() => toggleFav(i)} className="grid size-8 shrink-0 place-items-center rounded-full text-ink-3 hover:bg-hover">
                                <Star className={cn('size-4', favs.includes(key(i)) && 'fill-warning text-warning')} aria-hidden />
                            </button>
                            <button type="button" tabIndex={-1} disabled={on || bad} onClick={() => add(i)} className="flex min-h-10 min-w-0 flex-1 items-center gap-3 text-start">
                                <span className="ltr-iso w-16 shrink-0 text-[13px] font-semibold text-ink-2">{i.code}</span>
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate text-[14px] text-ink">{i.name}</span>
                                    <span className="block truncate text-[13px] text-ink-2">
                                        {i.type === 'package' ? `${t('cn.picker.package')}: ${i.includes.slice(0, 4).join(', ')}${i.includes.length > 4 ? '…' : ''}` : [i.department?.name, i.sample_type, i.tat_hours ? t('cn.picker.tat', { h: i.tat_hours }) : null, i.fasting ? t('cn.picker.fasting') : null, bad ? t('cn.picker.notApplicable') : null].filter(Boolean).join(' · ')}
                                    </span>
                                </span>
                                {i.price_needed ? (
                                    <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-warning-soft px-2.5 py-1 text-[13px] font-medium text-warning" data-testid="price-needed-badge"><AlertTriangle className="size-3.5" aria-hidden />{t('qa.price.needed')}</span>
                                ) : <span className="shrink-0 text-[14px] font-medium tabular-nums text-ink">{money(i.price)}</span>}
                                <span className={cn('grid size-8 shrink-0 place-items-center rounded-full', on ? 'text-success' : 'text-accent')}>
                                    {on ? <Check className="size-4" aria-hidden /> : <Plus className="size-4" aria-hidden />}
                                    <span className="sr-only">{on ? t('cn.picker.added') : t('cn.picker.add', { name: i.name })}</span>
                                </span>
                            </button>
                        </div>
                    );
                })}
            </div>
            <p className="text-xs text-ink-3 max-md:hidden">{t(onDone ? 'cn.picker.keysPay' : 'cn.picker.keys')}</p>
            <p className="sr-only" role="status" aria-live="polite">{t('cn.picker.count', { n: visible.length })}</p>
        </div>
    );
}
