import { useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { Link, router } from '@inertiajs/react';
import { ChevronRight, Search, SearchX } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { settingsIcon } from '@/components/settings/icons';
import { Button, Card, EmptyState, controlClass } from '@/components/ui';
import { searchSettings, settingsSections, type HubGroup, type SettingsEntry } from '@/lib/admin/settingsSearch';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';

/** Links to the inside of a page shown under it; the page itself holds the rest. */
const LINKS = 3;

/** Every setup page the person may open, by section, with a search that also finds single settings. The server decides the sections. */
export default function Settings({ groups }: { groups: HubGroup[] }) {
    const { t } = useI18n();
    const { can } = usePermission();
    const [q, setQ] = useState('');
    const [active, setActive] = useState(0);
    const results = useRef<HTMLUListElement>(null);
    const sections = useMemo(() => settingsSections(groups, can), [groups, can]);
    const found = useMemo(() => searchSettings(sections, q), [sections, q]);
    const searching = q.trim() !== '';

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
                                {found.map((e, i) => {
                                    const Icon = settingsIcon(e.page);
                                    return (
                                        <li key={e.id} id={`set-${i}`} role="option" aria-selected={i === active} onMouseMove={() => setActive(i)} className={cn(i === active && 'bg-accent-soft')}>
                                            <Link href={e.href} tabIndex={-1} className="flex min-h-12 items-center gap-3 px-4 py-2">
                                                <Icon className="size-4.5 shrink-0 text-accent" aria-hidden />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block text-[14px] font-medium text-ink">{t(e.label)}</span>
                                                    <span className="block truncate text-[12.5px] text-ink-3">{t(e.parent)}</span>
                                                </span>
                                                <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
                                            </Link>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </Card>
                ) : sections.map((s) => (
                    <section key={s.key} aria-labelledby={`hub-${s.key}`}>
                        <h2 id={`hub-${s.key}`} className="mb-2 px-1 text-[15px] font-semibold text-ink">{t(`ad.settings.g.${s.key}` as MessageKey)}</h2>
                        <Card className="p-1.5">
                            <ul className="grid gap-1 md:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                                {s.pages.map((p) => <Page key={p.entry.id} entry={p.entry} links={p.parts.filter((x) => x.link)} />)}
                            </ul>
                        </Card>
                    </section>
                ))}
            </div>
        </AppLayout>
    );
}

/** The whole cell opens the page; the small links open one part of it. */
function Page({ entry, links }: { entry: SettingsEntry; links: SettingsEntry[] }) {
    const { t } = useI18n();
    const Icon = settingsIcon(entry.page);
    return (
        <li className="relative flex min-w-0 gap-3 rounded-xl p-2.5 transition focus-within:bg-hover hover:bg-hover">
            <span className="grid size-9 shrink-0 place-items-center rounded-[10px] bg-accent-soft text-accent"><Icon className="size-4.5" aria-hidden /></span>
            <div className="min-w-0 flex-1">
                <Link href={entry.href} className="text-[14px] font-medium text-ink outline-none after:absolute after:inset-0 after:rounded-xl focus-visible:after:shadow-[var(--ring)]">{t(entry.label)}</Link>
                {entry.help ? <p className="text-[12.5px] text-ink-3">{t(entry.help)}</p> : null}
                {links.length > 0 ? (
                    <p className="relative mt-1 flex w-fit flex-wrap gap-x-3 text-[12.5px]">
                        {links.slice(0, LINKS).map((l) => <Link key={l.id} href={l.href} className="text-accent hover:underline max-md:py-1.5">{t(l.label)}</Link>)}
                        {links.length > LINKS ? <Link href={entry.href} className="text-ink-3 hover:underline max-md:py-1.5">{t('st.more', { n: links.length - LINKS })}</Link> : null}
                    </p>
                ) : null}
            </div>
        </li>
    );
}
