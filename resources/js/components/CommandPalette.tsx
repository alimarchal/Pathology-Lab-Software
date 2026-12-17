import { useEffect, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { CornerDownLeft, Moon, Plus, Search, Sun, type LucideIcon } from 'lucide-react';
import { NAV } from '@/lib/nav';
import { cn } from '@/lib/cn';

interface Command {
    id: string;
    label: string;
    group: 'Go to' | 'Actions';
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

export function CommandPalette({ open, onClose, onToggleTheme, isDark }: Props) {
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const input = useRef<HTMLInputElement>(null);

    const commands = useMemo<Command[]>(
        () => [
            ...NAV.map((n): Command => ({ id: n.key, label: n.label, group: 'Go to', icon: n.icon, run: () => router.visit(n.href) })),
            { id: 'new-order', label: 'New order', group: 'Actions', icon: Plus, keywords: 'create register', run: () => router.visit('/orders') },
            { id: 'new-patient', label: 'Register patient', group: 'Actions', icon: Plus, keywords: 'create add', run: () => router.visit('/patients') },
            { id: 'theme', label: isDark ? 'Switch to light mode' : 'Switch to dark mode', group: 'Actions', icon: isDark ? Sun : Moon, keywords: 'theme appearance', run: onToggleTheme },
        ],
        [isDark, onToggleTheme],
    );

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
        <div className="fixed inset-0 z-[60] flex items-start justify-center px-4 pt-[14vh]" onKeyDown={onKeyDown}>
            <div className="anim-fade absolute inset-0 bg-black/30 backdrop-blur-[2px]" onClick={onClose} aria-hidden />
            <div role="dialog" aria-modal="true" aria-label="Command palette" className="anim-pop relative w-full max-w-xl bg-surface/90 backdrop-blur-2xl overflow-hidden rounded-2xl shadow-[var(--shadow-lg)]">
                <div className="flex items-center gap-3 border-b border-line px-4">
                    <Search className="size-[18px] text-ink-3" aria-hidden />
                    <input
                        ref={input}
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder="Search pages and actions"
                        aria-label="Search commands"
                        className="h-14 flex-1 bg-transparent text-[15px] text-ink outline-none placeholder:text-ink-3 focus-visible:!shadow-none"
                    />
                    <kbd className="rounded-md bg-active px-1.5 py-0.5 text-[11px] text-ink-3">esc</kbd>
                </div>
                <ul role="listbox" className="max-h-[360px] overflow-auto p-2">
                    {results.length === 0 ? <li className="px-3 py-8 text-center text-[13px] text-ink-3">No results for “{query}”</li> : null}
                    {results.map((c, i) => {
                        const showGroup = i === 0 || results[i - 1]?.group !== c.group;
                        return (
                            <li key={c.id} role="presentation">
                                {showGroup ? <p className="px-3 pt-2 pb-1 text-xs font-medium text-ink-3">{c.group}</p> : null}
                                <button
                                    role="option"
                                    aria-selected={i === index}
                                    onMouseMove={() => setIndex(i)}
                                    onClick={() => run(c)}
                                    className={cn('flex h-10 w-full items-center gap-3 rounded-lg px-3 text-left text-sm text-ink', i === index && 'bg-accent text-white')}
                                >
                                    <c.icon className={cn('size-4', i === index ? 'text-white' : 'text-ink-3')} aria-hidden />
                                    <span className="flex-1">{c.label}</span>
                                    {i === index ? <CornerDownLeft className="size-3.5 opacity-80" aria-hidden /> : null}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </div>
    );
}
