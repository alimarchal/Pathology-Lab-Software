import { useCallback, useEffect, useState, type ReactNode } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { CommandPalette } from '@/components/CommandPalette';
import { ActingBanner } from '@/components/platform/ActingBanner';
import { AppHeader } from '@/components/shell/AppHeader';
import { BottomTabs } from '@/components/shell/BottomTabs';
import { FlashBridge } from '@/components/shell/FlashBridge';
import { AppSidebar } from '@/components/shell/Sidebar';
import { SidebarProvider, useSidebar } from '@/components/shell/SidebarContext';
import { useI18n } from '@/lib/i18n';
import { crumbsFor, type Crumb } from '@/lib/nav';
import { usePreferenceSync } from '@/lib/preferences';
import { setRecentUser } from '@/lib/recentPatients';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

interface Props {
    /** <title>, the page heading and the last breadcrumb. */
    title: string;
    /** One short line under the heading. */
    subtitle?: ReactNode;
    /** Page actions beside the heading (primary action last). */
    actions?: ReactNode;
    /** Pages use the full width by default; `narrow` limits long forms and reading pages. */
    narrow?: boolean;
    /** @deprecated full width is the default. */
    wide?: boolean;
    /** Override the breadcrumb (detail pages). Default: derived from the server menu (group / screen / title). */
    crumbs?: Crumb[];
    children: ReactNode;
}

/**
 * Application shell: collapsible sidebar (Ctrl/Cmd+B) beside an inset content card, breadcrumb bar, page heading, phone tab bar.
 * The menu is the server's `nav.items`; command palette on Ctrl/Cmd+K or "/".
 */
export default function AppLayout(props: Props) {
    return (
        <SidebarProvider>
            <Shell {...props} />
        </SidebarProvider>
    );
}

function Shell({ title, subtitle, actions, narrow, crumbs, children }: Props) {
    const { props, url } = usePage<SharedProps>();
    const { t } = useI18n();
    const { theme, toggle } = useTheme();
    const sidebar = useSidebar();
    const [palette, setPalette] = useState(false);
    const closePalette = useCallback(() => setPalette(false), []);
    usePreferenceSync();

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setPalette((o) => !o);
                return;
            }
            // "/" opens the search from anywhere, unless the person is typing in a field
            const el = e.target as HTMLElement | null;
            const typing = el !== null && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName) || el.closest('[role="dialog"]') !== null);
            if (e.key === '/' && !e.metaKey && !e.ctrlKey && !e.altKey && !typing) {
                e.preventDefault();
                setPalette(true);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    useEffect(() => {
        setRecentUser(props.auth?.user.id ?? 'anon');
    }, [props.auth?.user.id]);

    const phone = sidebar.viewport === 'phone';
    const collapsed = sidebar.state === 'collapsed' || sidebar.floating;
    const trail = crumbs ?? crumbsFor(url.split('?')[0] ?? '', props.nav, t, title);

    return (
        <div className={cn('print-shell-reset min-h-dvh', !phone && 'bg-[color-mix(in_srgb,var(--surface-3)_55%,var(--bg))]')}>
            <Head title={title} />
            <FlashBridge />
            <a href="#main" className="no-print sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-[80] focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2 focus:text-sm focus:shadow-md">
                {t('shell.skip')}
            </a>

            <AppSidebar />
            {phone ? <BottomTabs onMore={() => sidebar.setOpenMobile(true)} /> : null}

            <div className={cn('print-shell-reset transition-[padding] duration-200', phone ? '' : collapsed ? 'ps-16' : 'ps-64')}>
                <div className={cn('print-shell-reset flex min-w-0 flex-col bg-bg', phone ? 'min-h-dvh' : 'm-2 ms-0 min-h-[calc(100dvh-1rem)] rounded-[18px] shadow-sm')}>
                    <AppHeader crumbs={trail} onSearch={() => setPalette(true)} isDark={theme === 'dark'} onToggleTheme={toggle} />
                    <ActingBanner />
                    <main id="main" tabIndex={-1} className={cn('print-shell-reset w-full flex-1 px-4 pt-5 outline-none sm:px-6 lg:px-8', phone ? 'pb-24' : 'pb-10', narrow && 'max-w-[1080px]')}>
                        <div className="no-print mb-5 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                            <div className="min-w-0">
                                <h1 className="text-[24px] leading-tight font-bold tracking-tight text-ink sm:text-[26px]">{title}</h1>
                                {subtitle ? <div className="mt-1 text-[13.5px] text-ink-3">{subtitle}</div> : null}
                            </div>
                            {actions ? <div className="flex flex-wrap items-center gap-2 sm:shrink-0">{actions}</div> : null}
                        </div>
                        {children}
                    </main>
                </div>
            </div>
            <CommandPalette open={palette} onClose={closePalette} onToggleTheme={toggle} isDark={theme === 'dark'} />
        </div>
    );
}
