import { useEffect, useRef, type ReactNode } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { settingsIcon } from '@/components/settings/icons';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import type { Crumb } from '@/lib/nav';
import type { SharedProps } from '@/types/shared';

interface Props {
    title: string;
    subtitle?: ReactNode;
    actions?: ReactNode;
    /** Tables and designers use the full width: no section list, only the way back. */
    wide?: boolean;
    /** One column of settings: keeps label and control within reading distance on large screens. */
    narrow?: boolean;
    children: ReactNode;
}

/**
 * The one frame of every settings page: `All settings > page` in the breadcrumb and the pages of the same section beside the content
 * (pills that scroll sideways on phones). Sections and pages come from the server's hub, so nothing forbidden is listed.
 */
export default function SettingsLayout({ title, subtitle, actions, wide, narrow, children }: Props) {
    const { props, url } = usePage<SharedProps>();
    const { t } = useI18n();
    const navRef = useRef<HTMLElement>(null);
    const path = url.split(/[?#]/)[0] ?? '';
    const on = (href: string) => path === href || path.startsWith(`${href}/`);
    const pages = (props.nav?.hub ?? []).flatMap((group) => group.items.map((item) => ({ group, item })));
    const here = pages.filter((p) => on(p.item.href)).sort((a, b) => b.item.href.length - a.item.href.length)[0];
    // read-only catalog access opens some of these pages without giving a Settings entry: those people keep the ordinary breadcrumb
    const hub = props.nav?.items.some((i) => i.key === 'settings') ?? false;
    useSettingTarget();

    // phones: bring the current pill into view, beside the pinned way back
    useEffect(() => {
        const nav = navRef.current;
        const el = nav?.querySelector<HTMLElement>('[aria-current="page"]');
        if (!nav || !el || nav.scrollWidth <= nav.clientWidth) return;
        const a = el.getBoundingClientRect();
        const b = nav.getBoundingClientRect();
        nav.scrollLeft += document.documentElement.dir === 'rtl' ? a.right - b.right + 72 : a.left - b.left - 72;
    }, [path]);

    const name = here ? t(`ad.settings.i.${here.item.key}` as MessageKey) : title;
    const crumbs: Crumb[] | undefined = hub && here
        ? [{ label: t('nav.i.settings'), href: '/settings' }, { label: name, href: here.item.href }, ...(title === name || path === here.item.href ? [] : [{ label: title }])]
        : undefined;
    const siblings = here?.group.items ?? [];
    const list = !wide && siblings.length > 1;
    const back = 'flex h-10 shrink-0 items-center gap-1.5 text-[13.5px] font-medium text-ink-3 transition hover:text-ink';

    return (
        <AppLayout title={title} subtitle={subtitle} actions={actions} crumbs={crumbs}>
            <div className={cn('flex flex-col gap-5', list && 'lg:flex-row lg:gap-8')} data-testid="settings-frame">
                {hub || list ? (
                    <aside className={cn('no-print', list ? 'lg:sticky lg:top-20 lg:w-52 lg:shrink-0 lg:self-start' : 'md:hidden')}>
                        <nav ref={navRef} aria-label={t('st.pages')} className="-mx-4 flex items-center gap-1.5 overflow-x-auto px-4 [scrollbar-width:none] sm:mx-0 sm:px-0 lg:flex-col lg:items-stretch lg:gap-0.5 lg:overflow-visible" data-testid="settings-nav">
                            {hub ? <Link href="/settings" className={cn(back, 'lg:h-9 lg:px-3', list && 'max-lg:sticky max-lg:start-0 max-lg:z-10 max-lg:w-10 max-lg:justify-center max-lg:rounded-full max-lg:bg-surface max-lg:shadow-sm')}>
                                <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
                                <span className={cn(list && 'max-lg:sr-only')}>{t('nav.i.settings')}</span>
                            </Link> : null}
                            {list ? siblings.map((i) => {
                                const Icon = settingsIcon(i.key);
                                const active = i === here?.item;
                                return (
                                    <Link
                                        key={i.key} href={i.href} aria-current={active ? 'page' : undefined}
                                        className={cn('flex h-10 shrink-0 items-center gap-2.5 rounded-full px-3.5 text-[13.5px] font-medium whitespace-nowrap transition lg:h-auto lg:min-h-9 lg:rounded-[10px] lg:px-3 lg:py-1.5 lg:whitespace-normal', active ? 'bg-accent-soft text-accent' : 'bg-active text-ink-2 hover:text-ink lg:bg-transparent lg:hover:bg-hover')}
                                    >
                                        <Icon className="size-4 shrink-0" aria-hidden />
                                        {t(`ad.settings.i.${i.key}` as MessageKey)}
                                    </Link>
                                );
                            }) : null}
                        </nav>
                    </aside>
                ) : null}
                <div className={cn('min-w-0 flex-1', narrow && 'max-w-4xl')}>{children}</div>
            </div>
        </AppLayout>
    );
}

/** `/settings/printing#format` (a search hit): scrolls to that setting, marks it for a moment and puts the cursor in it. */
export function useSettingTarget(): void {
    const { url } = usePage();
    useEffect(() => {
        const id = decodeURIComponent(window.location.hash.slice(1));
        if (id === '') return;
        let timer = 0;
        let tries = 0;
        let found: HTMLElement | null = null;
        const find = () => {
            found = document.getElementById(id);
            if (!found) {
                if (tries++ < 20) timer = window.setTimeout(find, 150); // some pages load their values first
                return;
            }
            found.closest('details')?.setAttribute('open', '');
            found.scrollIntoView({ block: 'center' });
            found.setAttribute('data-found', '');
            (found.matches('button') ? found : found.querySelector<HTMLElement>('input, select, textarea, button'))?.focus({ preventScroll: true });
            timer = window.setTimeout(() => found?.removeAttribute('data-found'), 2500);
        };
        timer = window.setTimeout(find, 60);
        return () => {
            window.clearTimeout(timer);
            found?.removeAttribute('data-found');
        };
    }, [url]);
}
