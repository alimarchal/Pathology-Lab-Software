import { useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import { ChevronRight, Search, SearchX } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { Button, Card, EmptyState, controlClass } from '@/components/ui';
import { pageEntry, searchIndex, searchSettings, type HubGroup, type SettingsEntry } from '@/lib/admin/settingsSearch';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';

/** Every setup page the person may open, as plain rows, with a search over pages and the things inside them. The server decides the groups. */
export default function Settings({ groups }: { groups: HubGroup[] }) {
    const { t } = useI18n();
    const [q, setQ] = useState('');
    const [active, setActive] = useState(0);
    const results = useRef<HTMLUListElement>(null);
    const index = useMemo(() => searchIndex(groups), [groups]);
    const found = useMemo(() => searchSettings(index, q), [index, q]);
    const searching = q.trim() !== '';

    /** First key that has a text; `t()` answers with the key itself when there is none. */
    const text = (keys: string[], fallback = ''): string => {
        for (const k of keys) { const v = t(k as MessageKey); if (v !== k) return v; }
        return fallback;
    };
    const label = (e: SettingsEntry) => text(e.label, e.name.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()));

    const go = (to: number) => {
        const next = Math.max(0, Math.min(to, found.length - 1));
        setActive(next);
        results.current?.children[next]?.scrollIntoView({ block: 'nearest' });
    };
    const onKey = (e: KeyboardEvent<HTMLInputElement>) => {
        const hit = found[active];
        if (e.key === 'ArrowDown') go(active + 1);
        else if (e.key === 'ArrowUp') go(active - 1);
        else if (e.key === 'Enter' && hit) router.visit(hit.href);
        else if (e.key === 'Escape' && q !== '') setQ('');
        else return;
        e.preventDefault();
    };

    return (
        <AppLayout title={t('nav.i.settings')}>
            <div className="flex flex-col gap-6" data-testid="settings-hub">
                <div className="relative w-full max-w-xl">
                    <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                    <input
                        type="search" autoFocus autoComplete="off" value={q} placeholder={t('st.searchPh')} aria-label={t('st.search')} className={cn(controlClass, 'ps-9')} onKeyDown={onKey}
                        onChange={(e) => { setQ(e.target.value); setActive(0); }} data-testid="settings-search"
                        role="combobox" aria-expanded={searching && found.length > 0} aria-controls="settings-results" aria-activedescendant={searching && found[active] ? `set-${active}` : undefined}
                    />
                </div>

                {searching ? (
                    <Card className="max-w-3xl overflow-hidden">
                        <p className="sr-only" role="status">{t('st.found', { n: found.length })}</p>
                        {found.length === 0 ? (
                            <EmptyState icon={SearchX} title={t('st.none', { q: q.trim() })} description={t('st.noneHint')} action={<Button onClick={() => setQ('')}>{t('st.showAll')}</Button>} />
                        ) : (
                            <ul ref={results} id="settings-results" role="listbox" aria-label={t('st.search')} className="divide-y divide-line" data-testid="settings-results">
                                {found.map((e, i) => (
                                    <li key={e.id} id={`set-${i}`} role="option" aria-selected={i === active} onMouseMove={() => setActive(i)} className={cn(i === active && 'bg-accent-soft')}>
                                        <Row href={e.href} label={label(e)} help={text(e.parent)} tabIndex={-1} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                ) : (
                    <div className="gap-6 lg:columns-2 2xl:columns-3">
                        {groups.map((g) => (
                            <section key={g.key} className="mb-6 break-inside-avoid" aria-labelledby={`hub-${g.key}`}>
                                <h2 id={`hub-${g.key}`} className="mb-2 px-1 text-[15px] font-semibold text-ink">{text([`ad.settings.g.${g.key}`], g.key)}</h2>
                                <Card className="overflow-hidden">
                                    <ul className="divide-y divide-line">
                                        {g.items.map((i) => { const e = pageEntry(i, g.key); return <li key={i.key}><Row href={i.href} label={label(e)} help={text(e.help)} /></li>; })}
                                    </ul>
                                </Card>
                            </section>
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

function Row({ href, label, help, tabIndex }: { href: string; label: string; help: string; tabIndex?: number }) {
    return (
        <Link href={href} tabIndex={tabIndex} className="flex min-h-12 items-center gap-3 px-4 py-2 transition hover:bg-hover">
            <span className="min-w-0 flex-1">
                <span className="block text-[14px] font-medium text-ink">{label}</span>
                {help ? <span className="block truncate text-[12.5px] text-ink-3" title={help}>{help}</span> : null}
            </span>
            <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
        </Link>
    );
}
