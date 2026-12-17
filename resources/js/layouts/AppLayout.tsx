import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { Command, Menu, Moon, Search, Sun } from 'lucide-react';
import { QuickBookLauncher } from '@/components/appointments/QuickBook';
import { CommandPalette } from '@/components/CommandPalette';
import { FlashBridge } from '@/components/shell/FlashBridge';
import { NotificationBell } from '@/components/shell/NotificationBell';
import { SidebarContent } from '@/components/shell/Sidebar';
import { Sheet } from '@/components/ui';
import { useViewport } from '@/hooks/useMediaQuery';
import { useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

interface Props {
    title: string;
    /** Header-right slot (primary page action). */
    actions?: ReactNode;
    /** Remove the 1280 px max width (wide tables). */
    wide?: boolean;
    children: ReactNode;
}

/**
 * Permission-driven application shell. Sidebar = server `nav.items`; branch switcher; notification bell; user menu; command palette (Ctrl/Cmd+K).
 * desktop >= 1024: full sidebar - tablet 768-1023: icon rail - phone: drawer.
 */
export default function AppLayout({ title, actions, wide, children }: Props) {
    const { props } = usePage<SharedProps>();
    const { t } = useI18n();
    const { theme, toggle } = useTheme();
    const viewport = useViewport();
    const [paletteOpen, setPaletteOpen] = useState(false);
    const [drawer, setDrawer] = useState(false);
    const isDark = theme === 'dark';
    const closePalette = useCallback(() => setPaletteOpen(false), []);
    const closeDrawer = useCallback(() => setDrawer(false), []);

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

    useEffect(() => {
        if (viewport !== 'phone') setDrawer(false);
    }, [viewport]);

    const rail = viewport === 'tablet';

    return (
        <div className="min-h-screen">
            <Head title={title} />
            <FlashBridge />
            <a href="#main" className="no-print sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-[80] focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2 focus:text-sm focus:shadow-md">
                {t('shell.skip')}
            </a>

            {viewport !== 'phone' ? (
                <aside
                    className={cn(
                        'glass no-print fixed inset-y-0 start-0 z-30 flex flex-col border-e border-line bg-[var(--sidebar)] px-3 pt-4 pb-3',
                        rail ? 'w-[72px]' : 'w-60',
                    )}
                >
                    <SidebarContent rail={rail} />
                </aside>
            ) : (
                <Sheet open={drawer} onClose={closeDrawer} placement="start" title={props.app.name}>
                    <div className="flex h-[calc(100dvh-7rem)] flex-col">
                        <SidebarContent rail={false} onNavigate={closeDrawer} />
                    </div>
                </Sheet>
            )}

            <div className={cn('print-shell-reset', viewport === 'desktop' ? 'ps-60' : viewport === 'tablet' ? 'ps-[72px]' : '')}>
                <header className="glass no-print sticky top-0 z-20 flex h-14 items-center gap-2 border-b border-line px-4 sm:gap-4 sm:px-6 lg:px-8">
                    {viewport === 'phone' ? (
                        <button onClick={() => setDrawer(true)} aria-label={t('shell.menu')} className="-ms-1 grid size-9 shrink-0 place-items-center rounded-full text-ink-2 hover:bg-hover">
                            <Menu className="size-5" aria-hidden />
                        </button>
                    ) : null}
                    <h1 className="min-w-0 truncate text-[17px] font-semibold tracking-tight text-ink">{title}</h1>
                    <div className="flex-1" />
                    <button
                        onClick={() => setPaletteOpen(true)}
                        className="flex h-9 w-72 items-center gap-2 rounded-[10px] bg-active px-3 text-[13px] text-ink-2 transition hover:bg-[var(--border-strong)] max-md:w-9 max-md:justify-center max-md:px-0"
                                    >
                        <Search className="size-4" aria-hidden />
                        <span className="sr-only md:hidden">{t('palette.open')}</span>
                        <span className="flex-1 text-start max-md:hidden">{t('palette.placeholder')}</span>
                        <kbd className="flex items-center gap-0.5 rounded-md bg-surface px-1.5 py-0.5 text-[11px] text-ink-3 max-md:hidden">
                            <Command className="size-3" aria-hidden />K
                        </kbd>
                    </button>
                    <button onClick={toggle} aria-label={isDark ? t('theme.light') : t('theme.dark')} className="grid size-9 shrink-0 place-items-center rounded-full text-ink-2 hover:bg-hover">
                        {isDark ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />}
                    </button>
                    <QuickBookLauncher />
                    <NotificationBell />
                    {actions}
                </header>
                <main id="main" tabIndex={-1} className={cn('print-shell-reset mx-auto px-4 py-6 sm:px-6 sm:py-8 lg:px-8', wide ? 'max-w-none' : 'max-w-[1280px]')}>
                    {children}
                </main>
            </div>
            <CommandPalette open={paletteOpen} onClose={closePalette} onToggleTheme={toggle} isDark={isDark} />
        </div>
    );
}
