import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { Bell, Building2, ChevronsUpDown, Command, Moon, Search, Sun } from 'lucide-react';
import { NAV } from '@/lib/nav';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/cn';
import { CommandPalette } from '@/components/CommandPalette';
import { ToastProvider } from '@/components/ui';

interface Props {
    title: string;
    actions?: ReactNode;
    children: ReactNode;
}

export default function AppLayout({ title, actions, children }: Props) {
    const { url, props } = usePage<{ app: { name: string } }>();
    const { theme, toggle } = useTheme();
    const [paletteOpen, setPaletteOpen] = useState(false);
    const isDark = theme === 'dark';

    const closePalette = useCallback(() => setPaletteOpen(false), []);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setPaletteOpen((o) => !o);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    return (
        <ToastProvider>
            <div className="min-h-screen">
                <aside className="glass fixed inset-y-0 left-0 z-30 flex w-60 flex-col border-r border-line bg-[var(--sidebar)] px-3 pt-4 pb-3 max-lg:w-[72px]">
                    <div className="flex items-center gap-2.5 px-2 pb-4">
                        <div className="grid size-8 shrink-0 place-items-center rounded-[9px] bg-accent text-sm font-semibold text-white">P</div>
                        <span className="truncate text-[15px] font-semibold tracking-tight text-ink max-lg:hidden">{props.app.name}</span>
                    </div>

                    <button className="mb-3 flex h-12 items-center gap-2.5 rounded-xl bg-surface px-2.5 text-left shadow-sm transition hover:bg-hover max-lg:justify-center" aria-label="Switch branch">
                        <Building2 className="size-4 shrink-0 text-ink-3" />
                        <span className="min-w-0 flex-1 max-lg:hidden">
                            <span className="block truncate text-[13px] font-medium text-ink">Main Branch</span>
                            <span className="block truncate text-[11px] text-ink-3">Karachi · LAB-01</span>
                        </span>
                        <ChevronsUpDown className="size-3.5 shrink-0 text-ink-3 max-lg:hidden" />
                    </button>

                    <nav className="flex flex-1 flex-col gap-0.5 overflow-auto" aria-label="Main">
                        {NAV.map((n) => {
                            const active = url === n.href || url.startsWith(`${n.href}/`);
                            return (
                                <Link
                                    key={n.key}
                                    href={n.href}
                                    title={n.label}
                                    aria-current={active ? 'page' : undefined}
                                    className={cn(
                                        'flex h-9 items-center gap-3 rounded-lg px-2.5 text-[14px] font-medium transition max-lg:justify-center',
                                        active ? 'bg-accent-soft text-accent' : 'text-ink-2 hover:bg-hover hover:text-ink',
                                    )}
                                >
                                    <n.icon className="size-[18px] shrink-0" strokeWidth={active ? 2.2 : 1.9} />
                                    <span className="max-lg:hidden">{n.label}</span>
                                </Link>
                            );
                        })}
                    </nav>

                    <div className="flex items-center gap-2.5 rounded-xl px-2 py-2 max-lg:justify-center">
                        <div className="grid size-8 shrink-0 place-items-center rounded-full bg-active text-xs font-semibold text-ink-2">AR</div>
                        <div className="min-w-0 max-lg:hidden">
                            <p className="truncate text-[13px] font-medium text-ink">Ali Raza</p>
                            <p className="truncate text-[11px] text-ink-3">Lab Administrator</p>
                        </div>
                    </div>
                </aside>

                <div className="pl-60 max-lg:pl-[72px]">
                    <header className="glass sticky top-0 z-20 flex h-14 items-center gap-4 border-b border-line px-8">
                        <h1 className="text-[17px] font-semibold tracking-tight text-ink">{title}</h1>
                        <div className="flex-1" />
                        <button
                            onClick={() => setPaletteOpen(true)}
                            className="flex h-9 w-72 items-center gap-2 rounded-[10px] bg-active px-3 text-[13px] text-ink-3 transition hover:bg-[var(--border-strong)] max-md:w-9 max-md:justify-center max-md:px-0"
                            aria-label="Open command palette"
                        >
                            <Search className="size-4" />
                            <span className="flex-1 text-left max-md:hidden">Search or jump to…</span>
                            <kbd className="flex items-center gap-0.5 rounded-md bg-surface px-1.5 py-0.5 text-[11px] text-ink-3 max-md:hidden">
                                <Command className="size-3" />K
                            </kbd>
                        </button>
                        <button onClick={toggle} aria-label={isDark ? 'Switch to light mode' : 'Switch to dark mode'} className="grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover">
                            {isDark ? <Sun className="size-[18px]" /> : <Moon className="size-[18px]" />}
                        </button>
                        <button aria-label="Notifications" className="relative grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover">
                            <Bell className="size-[18px]" />
                            <span className="absolute top-2 right-2.5 size-2 rounded-full bg-danger ring-2 ring-[var(--surface)]" />
                        </button>
                        {actions}
                    </header>
                    <main className="mx-auto max-w-[1280px] px-8 py-8">{children}</main>
                </div>
            </div>
            <CommandPalette open={paletteOpen} onClose={closePalette} onToggleTheme={toggle} isDark={isDark} />
        </ToastProvider>
    );
}
