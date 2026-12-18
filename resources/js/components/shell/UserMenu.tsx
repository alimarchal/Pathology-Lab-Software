import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Bookmark, Globe, LogOut, Moon, Settings2, Sun } from 'lucide-react';
import { Button, Input, MenuItem, Popover, Sheet, useToast } from '@/components/ui';
import { saveView } from '@/lib/preferences';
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

/** Account menu: My settings (password, two-factor, notifications... live there), language, theme, save this view, sign out. */
export function UserMenu({ rail }: { rail: boolean }) {
    const { t, locale, setLocale } = useI18n();
    const { theme, toggle } = useTheme();
    const auth = usePage<SharedProps>().props.auth;
    const toast = useToast();
    const [naming, setNaming] = useState(false);
    const [name, setName] = useState('');
    if (!auth) return null;
    const role = auth.roles[0] ?? '';

    return (
        <>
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
                    <MenuItem icon={<Settings2 className="size-4 text-ink-3" aria-hidden />} onClick={() => { close(); router.visit('/account/settings'); }}>
                        {t('user.settings')}
                    </MenuItem>
                    {window.location.search !== '' ? (
                        <MenuItem icon={<Bookmark className="size-4 text-ink-3" aria-hidden />} onClick={() => { close(); setName(document.title.split(' · ')[0] ?? ''); setNaming(true); }}>
                            {t('ms.viewSave')}
                        </MenuItem>
                    ) : null}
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
        <Sheet open={naming} onClose={() => setNaming(false)} title={t('ms.viewSave')} placement="center">
            <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); if (name.trim() === '') return; saveView(name, window.location.pathname, window.location.search); setNaming(false); toast.success(t('ms.viewSaved')); }}>
                <Input label={t('ms.viewName')} value={name} onChange={(e) => setName(e.target.value)} maxLength={60} required data-autofocus />
                <div className="flex justify-end"><Button type="submit" variant="primary">{t('ms.viewSave')}</Button></div>
            </form>
        </Sheet>
        </>
    );
}
