import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import { ChevronRight, Command, Menu, Moon, PanelLeft, Search, Sun } from 'lucide-react';
import { QuickBookLauncher } from '@/components/appointments/QuickBook';
import { CommandPalette } from '@/components/CommandPalette';
import { ActingBanner } from '@/components/platform/ActingBanner';
import { FlashBridge } from '@/components/shell/FlashBridge';
import { NotificationBell } from '@/components/shell/NotificationBell';
import { SidebarContent } from '@/components/shell/Sidebar';
import { Sheet } from '@/components/ui';
import { useViewport } from '@/hooks/useMediaQuery';
import { useI18n } from '@/lib/i18n';
import { crumbsFor, type Crumb } from '@/lib/nav';
import { usePreferenceSync } from '@/lib/preferences';
import { useSidebarCollapsed } from '@/lib/sidebarState';
import { setRecentUser } from '@/lib/recentPatients';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

interface Props {
    title: string;
    /** Header-right slot (primary page action). */
    actions?: ReactNode;
    /** Remove the 1280 px max width (wide tables). */
    wide?: boolean;
    /** Override the breadcrumb (detail pages). Default: derived from the server nav (Settings and Accounting pages). */
    crumbs?: Crumb[];
    children: ReactNode;
}

/** `Settings / Roles / Cashier`: the trail in the header, starter-kit style. Parents are links; the page title itself is the h1 at the end. Hidden in print. */
function HeaderCrumbs({ crumbs, title }: { crumbs: ReadonlyArray<Crumb>; title: string }) {
    const { t } = useI18n();
    const parents = crumbs.length >= 2 ? crumbs.slice(0, -1) : [];
    return (
        <nav aria-label={t('nav.crumb')} className="no-print min-w-0" data-testid="breadcrumb">
            <ol className="flex min-w-0 items-center gap-1.5 text-[14px] text-ink-3">
                {parents.map((c, i) => (
                    <li key={`${i}-${c.label}`} className="hidden items-center gap-1.5 sm:inline-flex">
                        {c.href ? <Link href={c.href} className="rounded hover:text-ink hover:underline">{c.label}</Link> : <span>{c.label}</span>}
                        <ChevronRight className="size-3.5 rtl:rotate-180" aria-hidden />
                    </li>
                ))}
                <li className="min-w-0"><h1 className="truncate text-[15px] font-semibold tracking-tight text-ink" aria-current="page">{title}</h1></li>
            </ol>
        </nav>
    );
}

/**
 * Permission-driven application shell. Sidebar = server `nav.items`; branch switcher; notification bell; user menu; command palette (Ctrl/Cmd+K).
 * desktop >= 1024: full sidebar - tablet 768-1023: icon rail - phone: drawer.
 */
export default function AppLayout({ title, actions, wide, crumbs, children }: Props) {
    const { props, url } = usePage<SharedProps>();
    const { t } = useI18n();
    const { theme, toggle } = useTheme();
    const viewport = useViewport();
    const [paletteOpen, setPaletteOpen] = useState(false);
    const [drawer, setDrawer] = useState(false);
    const isDark = theme === 'dark';
    const closePalette = useCallback(() => setPaletteOpen(false), []);
    usePreferenceSync();
    const { collapsed, toggle: toggleSidebar } = useSidebarCollapsed(viewport === 'tablet');
    const rail = viewport !== 'phone' && collapsed;
    const closeDrawer = useCallback(() => setDrawer(false), []);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setPaletteOpen((o) => !o);
                return;
            }
            // "/" opens the patient search from anywhere, unless the person is typing in a field
            const el = e.target as HTMLElement | null;
            const typing = el !== null && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.closest('[role="dialog"]') !== null);
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'b') {
                e.preventDefault();
                toggleSidebar();
                return;
            }
            if (e.key === '/' && !e.metaKey && !e.ctrlKey && !e.altKey && !typing) {
                e.preventDefault();
                setPaletteOpen(true);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [toggleSidebar]);

    useEffect(() => {
        setRecentUser(props.auth?.user.id ?? 'anon');
    }, [props.auth?.user.id]);

    useEffect(() => {
        if (viewport !== 'phone') setDrawer(false);
    }, [viewport]);

    const trail = crumbs ?? crumbsFor(url.split('?')[0] ?? '', props.nav, t, title);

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
                        'no-print fixed inset-y-0 start-0 z-30 flex flex-col border-e border-line bg-[var(--sidebar)] px-3 pt-3 pb-3 transition-[width] duration-200',
                        rail ? 'w-[68px]' : 'w-64',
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

            <div className={cn('print-shell-reset', viewport === 'phone' ? '' : rail ? 'ps-[68px]' : 'ps-64', 'transition-[padding] duration-200')}>
                <header className="glass no-print sticky top-0 z-20 flex h-14 items-center gap-2 border-b border-line px-4 sm:gap-3 sm:px-6 lg:px-8">
                    {viewport === 'phone' ? (
                        <button onClick={() => setDrawer(true)} aria-label={t('shell.menu')} className="-ms-1 grid size-9 shrink-0 place-items-center rounded-lg text-ink-2 hover:bg-hover">
                            <Menu className="size-5" aria-hidden />
                        </button>
                    ) : (
                        <button onClick={toggleSidebar} aria-label={t('ui.sidebar.toggle')} aria-pressed={!collapsed} title={`${collapsed ? t('ui.sidebar.expand') : t('ui.sidebar.collapse')} (Ctrl+B)`} data-testid="sidebar-toggle" className="-ms-1 grid size-9 shrink-0 place-items-center rounded-lg text-ink-2 hover:bg-hover hover:text-ink">
                            <PanelLeft className="size-[18px] rtl:-scale-x-100" aria-hidden />
                        </button>
                    )}
                    <span className="h-5 w-px shrink-0 bg-line" role="presentation" />
                    <HeaderCrumbs crumbs={trail} title={title} />
                    <div className="flex-1" />
                    <button
                        onClick={() => setPaletteOpen(true)}
                        aria-keyshortcuts="Control+K /" data-testid="global-search" title={t('ux.search.shortcut')}
                        className="flex h-9 w-72 items-center gap-2 rounded-[10px] bg-active px-3 text-[13px] text-ink-2 transition hover:bg-[var(--border-strong)] max-md:w-9 max-md:justify-center max-md:px-0"
                                    >
                        <Search className="size-4" aria-hidden />
                        <span className="sr-only md:hidden">{t('palette.open')}</span>
                        <span className="flex-1 text-start max-md:hidden">{t('palette.placeholder')}</span>
                        <kbd className="flex items-center gap-0.5 rounded-md bg-surface px-1.5 py-0.5 text-[11px] text-ink-3 max-md:hidden" title={t('ux.search.shortcut')}>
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
                <ActingBanner />
                <main id="main" tabIndex={-1} className={cn('print-shell-reset mx-auto px-4 py-6 sm:px-6 sm:py-8 lg:px-8', wide ? 'max-w-none' : 'max-w-[1280px]')}>
                    {children}
                </main>
            </div>
            <CommandPalette open={paletteOpen} onClose={closePalette} onToggleTheme={toggle} isDark={isDark} />
        </div>
    );
}
