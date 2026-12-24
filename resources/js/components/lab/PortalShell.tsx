import type { ReactNode } from 'react';
import { Head, router } from '@inertiajs/react';
import { Globe, LogOut, Moon, Sun } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';

/** Minimal mobile-first frame for the patient-facing pages (login, forced password change, own reports). No staff chrome. */
export function PortalShell({ title, children, logout, brand, width = 'max-w-[440px]' }: { title: string; brand?: string; children: ReactNode; logout?: boolean; width?: string }) {
    const { t, locale, setLocale } = useI18n();
    const { theme, toggle } = useTheme();
    return (
        <div className="min-h-dvh bg-bg">
            <Head title={title} />
            <header className={`flex h-16 items-center gap-1 px-3 sm:px-6 ${logout ? 'sticky top-0 z-20 border-b border-line bg-surface' : ''}`}>
                <div className="flex min-w-0 items-center gap-2.5">
                    <div className="grid size-8 place-items-center rounded-[10px] bg-accent-solid text-sm font-semibold text-white" aria-hidden>{(brand ?? 'P').slice(0, 1)}</div>
                    <span className="min-w-0 leading-tight"><span className="block truncate text-[15px] font-semibold text-ink">{brand ?? t('portal.brand')}</span>{brand ? <span className="block text-[12px] text-ink-3">{t('portal.brand')}</span> : null}</span>
                </div>
                <div className="flex-1" />
                <button onClick={() => setLocale(locale === 'ur' ? 'en' : 'ur')} className="inline-flex h-11 items-center gap-1.5 rounded-full px-3 text-[14px] font-medium text-ink-2 hover:bg-hover">
                    <Globe className="size-4" aria-hidden />{locale === 'ur' ? 'English' : 'اردو'}
                </button>
                <button onClick={toggle} aria-label={theme === 'dark' ? t('theme.light') : t('theme.dark')} className="grid size-11 place-items-center rounded-full text-ink-2 hover:bg-hover">
                    {theme === 'dark' ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />}
                </button>
                {logout ? (
                    <button onClick={() => router.post('/portal/logout')} className="inline-flex h-11 whitespace-nowrap items-center gap-1.5 rounded-full px-3 text-[14px] font-medium text-ink-2 hover:bg-hover">
                        <LogOut className="size-4 rtl:rotate-180" aria-hidden />{t('portal.logout')}
                    </button>
                ) : null}
            </header>
            <main id="main" className={`mx-auto w-full px-4 pt-6 pb-16 sm:px-6 ${width}`}>{children}</main>
            <footer className="px-4 pb-8 text-center text-xs text-ink-3">{t('portal.privacy')}</footer>
        </div>
    );
}
