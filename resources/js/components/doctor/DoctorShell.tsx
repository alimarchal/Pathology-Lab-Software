import type { ReactNode } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Globe, LogOut, Moon, Sun } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';

type Tab = 'home' | 'orders' | 'commissions' | 'profile';

const TABS: Array<{ key: Tab; href: string; label: MessageKey }> = [
    { key: 'home', href: '/doctor', label: 'dp.nav.home' },
    { key: 'orders', href: '/doctor/orders', label: 'dp.nav.orders' },
    { key: 'commissions', href: '/doctor/commissions', label: 'dp.nav.commissions' },
    { key: 'profile', href: '/doctor/profile', label: 'dp.nav.profile' },
];

/** Mobile-first frame of the referring-doctor portal: no staff chrome, four tabs, language and theme switches, sign-out. */
export function DoctorShell({ title, active, children, width = 'max-w-[960px]', bare = false }: { title: string; active?: Tab; children: ReactNode; width?: string; bare?: boolean }) {
    const { t, locale, setLocale } = useI18n();
    const { theme, toggle } = useTheme();
    const flash = (usePage().props as { flash?: { success?: string | null; error?: string | null } }).flash;
    return (
        <div className="min-h-dvh bg-bg">
            <Head title={title} />
            <header className="flex h-14 items-center gap-2 px-4 sm:px-6">
                <div className="flex min-w-0 items-center gap-2.5">
                    <div className="grid size-8 shrink-0 place-items-center rounded-[10px] bg-accent-solid text-sm font-semibold text-white" aria-hidden>D</div>
                    <span className="truncate text-[15px] font-semibold text-ink">{t('dp.brand')}</span>
                </div>
                <div className="flex-1" />
                <button type="button" onClick={() => setLocale(locale === 'ur' ? 'en' : 'ur')} className="inline-flex h-9 items-center gap-1.5 rounded-full px-3 text-[13px] font-medium text-ink-2 hover:bg-hover">
                    <Globe className="size-4" aria-hidden />{locale === 'ur' ? 'English' : 'اردو'}
                </button>
                <button type="button" onClick={toggle} aria-label={theme === 'dark' ? t('theme.light') : t('theme.dark')} className="grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover">
                    {theme === 'dark' ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />}
                </button>
                {bare ? null : (
                    <button type="button" onClick={() => router.post('/doctor/logout')} className="inline-flex h-9 items-center gap-1.5 whitespace-nowrap rounded-full px-3 text-[13px] font-medium text-ink-2 hover:bg-hover" data-testid="doctor-logout">
                        <LogOut className="size-4 rtl:rotate-180" aria-hidden /><span className="hidden sm:inline">{t('dp.logout')}</span>
                    </button>
                )}
            </header>
            {bare || !active ? null : (
                <nav aria-label={t('dp.nav.label')} className={cn('mx-auto w-full px-4 sm:px-6', width)}>
                    <ul className="flex gap-1 overflow-x-auto border-b border-line pb-px" role="list">
                        {TABS.map((tab) => (
                            <li key={tab.key} className="shrink-0">
                                <Link href={tab.href} aria-current={active === tab.key ? 'page' : undefined}
                                    className={cn('inline-flex h-10 items-center rounded-t-lg px-3.5 text-[14px] font-medium', active === tab.key ? 'border-b-2 border-accent text-accent' : 'text-ink-3 hover:text-ink')}>
                                    {t(tab.label)}
                                </Link>
                            </li>
                        ))}
                    </ul>
                </nav>
            )}
            <main id="main" className={cn('mx-auto w-full px-4 pt-6 pb-16 sm:px-6', width)}>
                {flash?.success ? <p role="status" className="mb-4 rounded-xl bg-success-soft px-4 py-2.5 text-[14px] text-success">{flash.success}</p> : null}
                {flash?.error ? <p role="alert" className="mb-4 rounded-xl bg-danger-soft px-4 py-2.5 text-[14px] text-danger">{flash.error}</p> : null}
                {children}
            </main>
            <footer className="px-4 pb-8 text-center text-xs text-ink-3">{t('dp.privacy')}</footer>
        </div>
    );
}
