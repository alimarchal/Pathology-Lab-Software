import { router, usePage } from '@inertiajs/react';
import { Globe, KeyRound, LogOut, Moon, ShieldCheck, Sun } from 'lucide-react';
import { Popover, MenuItem } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';
import { cn } from '@/lib/cn';
import { clearRecentPatients } from '@/lib/recentPatients';
import type { SharedProps } from '@/types/shared';

const initials = (name: string): string =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase() ?? '')
        .join('');

/** Account menu: password, 2FA, language, theme, sign out. */
export function UserMenu({ rail }: { rail: boolean }) {
    const { t, locale, setLocale } = useI18n();
    const { theme, toggle } = useTheme();
    const auth = usePage<SharedProps>().props.auth;
    if (!auth) return null;
    const role = auth.roles[0] ?? '';

    return (
        <Popover
            label={t('user.menu')}
            role="menu"
            placement="top"
            className="block"
            panelClassName="w-64 min-w-full"
            trigger={(p) => (
                <button {...p} className={cn('flex w-full items-center gap-2.5 rounded-xl px-2 py-2 transition hover:bg-hover', rail && 'justify-center')}>
                    <span className="grid size-8 shrink-0 place-items-center rounded-full bg-active text-xs font-semibold text-ink-2">{initials(auth.user.name)}</span>
                    {rail ? (
                        <span className="sr-only">{t('user.menu')}</span>
                    ) : (
                        <span className="min-w-0 text-start">
                            <span className="block truncate text-[13px] font-medium text-ink">{auth.user.name}</span>
                            <span className="block truncate text-[11px] text-ink-3">{role}</span>
                            <span className="sr-only">{t('user.menu')}</span>
                        </span>
                    )}
                </button>
            )}
        >
            {({ close }) => (
                <>
                    <div className="px-2.5 pt-1.5 pb-2">
                        <p className="truncate text-[13px] font-semibold text-ink">{auth.user.name}</p>
                        <p className="truncate text-[12px] text-ink-3">{auth.user.email}</p>
                    </div>
                    <div className="my-1 h-px bg-line" role="separator" />
                    <MenuItem icon={<KeyRound className="size-4 text-ink-3" aria-hidden />} onClick={() => { close(); router.visit('/account/password'); }}>
                        {t('user.password')}
                    </MenuItem>
                    <MenuItem icon={<ShieldCheck className="size-4 text-ink-3" aria-hidden />} onClick={() => { close(); router.visit('/account/two-factor'); }}>
                        {t('user.twofactor')}
                    </MenuItem>
                    <MenuItem icon={<Globe className="size-4 text-ink-3" aria-hidden />} onClick={() => { setLocale(locale === 'en' ? 'ur' : 'en'); close(); }}>
                        {locale === 'en' ? 'اردو' : 'English'}
                    </MenuItem>
                    <MenuItem icon={theme === 'dark' ? <Sun className="size-4 text-ink-3" aria-hidden /> : <Moon className="size-4 text-ink-3" aria-hidden />} onClick={() => { toggle(); close(); }}>
                        {theme === 'dark' ? t('theme.light') : t('theme.dark')}
                    </MenuItem>
                    <div className="my-1 h-px bg-line" role="separator" />
                    <MenuItem danger icon={<LogOut className="size-4" aria-hidden />} onClick={() => { clearRecentPatients(); router.post('/logout'); }}>
                        {t('user.logout')}
                    </MenuItem>
                </>
            )}
        </Popover>
    );
}
