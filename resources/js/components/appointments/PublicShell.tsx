import type { ReactNode } from 'react';
import { Head } from '@inertiajs/react';
import { Globe, Moon, Sun } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';

/** Frame for the signed public appointment pages: the lab's own name, language and theme switch, no staff chrome and no patient-portal wording. */
export function PublicShell({ title, lab, children, width = 'max-w-[480px]' }: { title: string; lab: string; children: ReactNode; width?: string }) {
    const { t, locale, setLocale } = useI18n();
    const { theme, toggle } = useTheme();
    return (
        <div className="min-h-dvh bg-bg">
            <Head title={title} />
            <header className="flex h-14 items-center gap-2 px-4 sm:px-6">
                <div className="flex min-w-0 items-center gap-2.5">
                    <div className="grid size-8 shrink-0 place-items-center rounded-[10px] bg-accent-solid text-sm font-semibold text-white" aria-hidden>{lab.charAt(0).toUpperCase() || 'L'}</div>
                    <span className="truncate text-[15px] font-semibold text-ink">{lab}</span>
                </div>
                <div className="flex-1" />
                <button onClick={() => setLocale(locale === 'ur' ? 'en' : 'ur')} className="inline-flex h-9 items-center gap-1.5 rounded-full px-3 text-[13px] font-medium whitespace-nowrap text-ink-2 hover:bg-hover">
                    <Globe className="size-4" aria-hidden />{locale === 'ur' ? 'English' : 'اردو'}
                </button>
                <button onClick={toggle} aria-label={theme === 'dark' ? t('theme.light') : t('theme.dark')} className="grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover">
                    {theme === 'dark' ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />}
                </button>
            </header>
            <main id="main" className={`mx-auto w-full px-4 pt-6 pb-16 sm:px-6 ${width}`}>{children}</main>
            <footer className="px-4 pb-8 text-center text-xs text-ink-3">{t('pub.privacy')}</footer>
        </div>
    );
}
