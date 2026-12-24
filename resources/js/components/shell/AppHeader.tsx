import { Link, usePage } from '@inertiajs/react';
import { ChevronRight, Languages, Menu, Moon, PanelLeft, Search, Sun } from 'lucide-react';
import { QuickBookLauncher } from '@/components/appointments/QuickBook';
import { HelpButton } from '@/components/shell/Help';
import { NotificationBell } from '@/components/shell/NotificationBell';
import { useSidebar } from '@/components/shell/SidebarContext';
import { IconButton } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import type { Crumb } from '@/lib/nav';
import type { SharedProps } from '@/types/shared';

/** `Settings & admin > Users > Sara`: the last item is the page itself. */
function Breadcrumbs({ crumbs }: { crumbs: ReadonlyArray<Crumb> }) {
    const { t } = useI18n();
    return (
        <nav aria-label={t('nav.crumb')} className="min-w-0 flex-1" data-testid="breadcrumb">
            <ol className="flex min-w-0 items-center gap-1 text-[13px] text-ink-3">
                {crumbs.map((c, i) => {
                    const last = i === crumbs.length - 1;
                    return (
                        <li key={`${i}-${c.label}`} className={cn('inline-flex items-center gap-1', last ? 'min-w-0' : 'shrink-0')}>
                            {i > 0 ? <ChevronRight className="size-3.5 shrink-0 opacity-60 rtl:rotate-180" aria-hidden /> : null}
                            {c.href && !last ? <Link href={c.href} className="rounded hover:text-ink">{c.label}</Link> : <span aria-current={last ? 'page' : undefined} className={cn('truncate', last && 'font-medium text-ink')}>{c.label}</span>}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}

/** Top bar: sidebar toggle, where you are, search, book appointment, language, theme, notifications. */
export function AppHeader({ crumbs, onSearch, isDark, onToggleTheme }: { crumbs: ReadonlyArray<Crumb>; onSearch: () => void; isDark: boolean; onToggleTheme: () => void }) {
    const sidebar = useSidebar();
    const { t, locale, setLocale } = useI18n();
    const { props } = usePage<SharedProps>();
    const phone = sidebar.viewport === 'phone';
    const drawer = sidebar.viewport !== 'desktop';
    const label = drawer ? t('shell.menu') : sidebar.state === 'expanded' ? t('shell.sidebar.collapse') : t('shell.sidebar.expand');

    return (
        <header className={cn('glass no-print sticky top-0 z-20 flex h-14 items-center gap-1 border-b border-line px-2 sm:gap-1.5 sm:px-4', !phone && 'rounded-t-[18px]')} data-testid="app-header">
            <IconButton
                label={label}
                title={drawer ? label : `${label} (Ctrl B)`}
                icon={phone ? <Menu className="size-5" aria-hidden /> : <PanelLeft className="size-[18px] rtl:-scale-x-100" aria-hidden />}
                aria-haspopup={drawer ? 'dialog' : undefined}
                aria-expanded={drawer ? sidebar.drawer : sidebar.state === 'expanded'}
                onClick={sidebar.toggle}
                data-testid="sidebar-trigger"
            />
            {phone ? (
                <span dir="auto" className="min-w-0 flex-1 truncate text-[15px] font-semibold text-ink">{props.auth?.company?.name ?? props.app.name}</span>
            ) : (
                <>
                    <span className="mx-1 h-5 w-px shrink-0 bg-line" aria-hidden />
                    <Breadcrumbs crumbs={crumbs} />
                </>
            )}
            <button
                type="button"
                onClick={onSearch}
                aria-keyshortcuts="Control+K Meta+K /"
                aria-label={phone ? t('palette.open') : `${t('palette.placeholder')} Ctrl K`}
                title={t('ux.search.shortcut')}
                data-testid="global-search"
                className="flex size-9 shrink-0 items-center justify-center gap-2 rounded-[10px] text-[13px] text-ink-2 transition hover:bg-hover lg:w-56 lg:justify-start lg:bg-active lg:px-3 xl:w-72"
            >
                <Search className="size-[18px] shrink-0 lg:size-4" aria-hidden />
                <span className="hidden flex-1 truncate text-start lg:block">{t('palette.placeholder')}</span>
                <kbd className="hidden rounded-md bg-surface px-1.5 py-0.5 text-[11px] font-medium shadow-sm lg:block" dir="ltr">Ctrl K</kbd>
            </button>
            <QuickBookLauncher />
            <HelpButton />
            <button
                type="button"
                onClick={() => setLocale(locale === 'en' ? 'ur' : 'en')}
                lang={locale === 'en' ? 'ur' : 'en'}
                className="flex h-9 shrink-0 items-center gap-1 rounded-full px-2 text-[13px] font-medium text-ink-2 hover:bg-hover max-sm:hidden"
                data-testid="language-toggle"
            >
                <Languages className="size-[18px]" aria-hidden />
                <span className="leading-none">{locale === 'en' ? 'اردو' : 'English'}</span>
            </button>
            <IconButton label={isDark ? t('theme.light') : t('theme.dark')} icon={isDark ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />} onClick={onToggleTheme} className="max-sm:hidden" data-testid="theme-toggle" />
            <NotificationBell />
        </header>
    );
}
