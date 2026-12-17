import { useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { CornerDownLeft, Globe, KeyRound, Moon, Plus, Search, Sun, type LucideIcon } from 'lucide-react';
import { navIcon, navLabelKey } from '@/lib/nav';
import { usePermission } from '@/lib/permissions';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

interface Command {
    id: string;
    label: string;
    group: string;
    icon: LucideIcon;
    keywords?: string;
    run: () => void;
}

interface Props {
    open: boolean;
    onClose: () => void;
    onToggleTheme: () => void;
    isDark: boolean;
}

/** Ctrl/Cmd+K. "Go to" entries come from the server nav (already permission-filtered); actions are gated with usePermission(). */
export function CommandPalette({ open, onClose, onToggleTheme, isDark }: Props) {
    const { t, locale, setLocale } = useI18n();
    const { can } = usePermission();
    const nav = usePage<SharedProps>().props.nav;
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const input = useRef<HTMLInputElement>(null);

    const commands = useMemo<Command[]>(() => {
        const goTo = t('palette.goto');
        const actions = t('palette.actions');
        const list: Command[] = (nav?.items ?? []).map((n) => {
            const k = navLabelKey(n.key);
            return { id: n.key, label: k ? t(k) : n.label, group: goTo, icon: navIcon(n.key), run: () => router.visit(n.href) };
        });
        if (can('orders.create')) list.push({ id: 'new-order', label: t('palette.newOrder'), group: actions, icon: Plus, keywords: 'create register', run: () => router.visit('/orders') });
        if (can('patients.create')) list.push({ id: 'new-patient', label: t('palette.newPatient'), group: actions, icon: Plus, keywords: 'create add register', run: () => router.visit('/patients') });
        list.push(
            { id: 'password', label: t('user.password'), group: actions, icon: KeyRound, keywords: 'account security', run: () => router.visit('/account/password') },
            { id: 'theme', label: isDark ? t('theme.light') : t('theme.dark'), group: actions, icon: isDark ? Sun : Moon, keywords: 'theme appearance', run: onToggleTheme },
            { id: 'lang', label: locale === 'en' ? 'اردو' : 'English', group: actions, icon: Globe, keywords: 'language urdu english', run: () => setLocale(locale === 'en' ? 'ur' : 'en') },
        );
        return list;
    }, [nav, can, isDark, onToggleTheme, t, locale, setLocale]);

    const results = useMemo(() => {
        const q = query.trim().toLowerCase();
        return q ? commands.filter((c) => `${c.label} ${c.keywords ?? ''}`.toLowerCase().includes(q)) : commands;
    }, [commands, query]);

    useEffect(() => {
        if (open) {
            setQuery('');
            setIndex(0);
            window.setTimeout(() => input.current?.focus(), 0);
        }
    }, [open]);

    useEffect(() => setIndex(0), [query]);

    if (!open) return null;

    const run = (c: Command | undefined) => {
        if (!c) return;
        onClose();
        c.run();
    };

    const onKeyDown = (e: React.KeyboardEvent) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setIndex((i) => Math.min(i + 1, results.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setIndex((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            run(results[index]);
        } else if (e.key === 'Escape') {
            onClose();
        }
    };

    return (
        <div className="no-print fixed inset-0 z-[60] flex items-start justify-center px-4 pt-[14vh]" onKeyDown={onKeyDown}>
            <div className="anim-fade absolute inset-0 bg-black/30 backdrop-blur-[2px]" onClick={onClose} aria-hidden />
            <div role="dialog" aria-modal="true" aria-label={t('palette.title')} className="anim-pop relative w-full max-w-xl overflow-hidden rounded-2xl bg-surface shadow-[var(--shadow-lg)]">
                <div className="flex items-center gap-3 border-b border-line px-4">
                    <Search className="size-[18px] text-ink-3" aria-hidden />
                    <input
                        ref={input}
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('palette.search')}
                        aria-label={t('palette.search')}
                        role="combobox"
                        aria-expanded="true"
                        aria-controls="palette-list"
                        aria-activedescendant={results[index] ? `palette-${results[index].id}` : undefined}
                        className="h-14 flex-1 bg-transparent text-[15px] text-ink outline-none placeholder:text-ink-3 focus-visible:!shadow-none"
                    />
                    <kbd className="rounded-md bg-active px-1.5 py-0.5 text-[11px] text-ink-2">esc</kbd>
                </div>
                <ul id="palette-list" role="listbox" aria-label={t('palette.title')} className="max-h-[360px] overflow-auto p-2">
                    {results.length === 0 ? (
                        <li role="presentation" className="px-3 py-8 text-center text-[13px] text-ink-3">
                            {t('palette.none', { q: query })}
                        </li>
                    ) : null}
                    {results.map((c, i) => {
                        const showGroup = i === 0 || results[i - 1]?.group !== c.group;
                        return [
                            showGroup ? (
                                <li key={`g-${c.group}`} role="presentation" className="px-3 pt-2 pb-1 text-xs font-medium text-ink-3">
                                    {c.group}
                                </li>
                            ) : null,
                            <li
                                key={c.id}
                                id={`palette-${c.id}`}
                                role="option"
                                aria-selected={i === index}
                                onMouseMove={() => setIndex(i)}
                                onClick={() => run(c)}
                                className={cn('flex h-10 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-start text-sm', i === index ? 'bg-accent-solid text-white' : 'text-ink')}
                            >
                                <c.icon className={cn('size-4', i === index ? 'text-white' : 'text-ink-3')} aria-hidden />
                                <span className="flex-1">{c.label}</span>
                                {i === index ? <CornerDownLeft className="size-3.5 opacity-80 rtl:-scale-x-100" aria-hidden /> : null}
                            </li>,
                        ];
                    })}
                </ul>
            </div>
        </div>
    );
}
