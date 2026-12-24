import type { ReactNode } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { Languages, Moon, ServerCog, ShieldCheck, Sun } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import { useTheme } from '@/lib/theme';
import type { SharedProps } from '@/types/shared';

/** Signed-out pages: a quiet brand panel beside the form on wide screens, the form alone on small ones. */
export default function GuestLayout({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
    const { t, locale, setLocale } = useI18n();
    const { theme, toggle } = useTheme();
    const points = [{ icon: ServerCog, text: t('lg.point1') }, { icon: Languages, text: t('lg.point2') }, { icon: ShieldCheck, text: t('lg.point3') }];
    return (
        <div className="grid min-h-dvh bg-bg lg:grid-cols-2">
            <Head title={title} />
            <aside className="hidden flex-col justify-between bg-accent-solid p-12 text-white lg:flex">
                <Brand onAccent />
                <div className="max-w-md">
                    <p className="text-[28px] leading-10 font-semibold tracking-tight">{t('lg.tagline')}</p>
                    <ul className="mt-8 flex flex-col gap-4 text-[15px]">
                        {points.map(({ icon: Icon, text }) => <li key={text} className="flex items-center gap-3"><Icon className="size-5 shrink-0" aria-hidden />{text}</li>)}
                    </ul>
                </div>
                <span />
            </aside>
            <div className="flex min-h-dvh flex-col px-5 py-5 sm:px-8">
                <div className="flex items-center justify-end gap-1">
                    <button type="button" onClick={() => setLocale(locale === 'ur' ? 'en' : 'ur')} lang={locale === 'ur' ? 'en' : 'ur'} className="flex h-10 items-center gap-2 rounded-full px-3 text-[14px] text-ink-2 hover:bg-hover"><Languages className="size-4" aria-hidden />{locale === 'ur' ? 'English' : 'اردو'}</button>
                    <button type="button" onClick={toggle} aria-label={t('ms.theme')} aria-pressed={theme === 'dark'} className="grid size-10 place-items-center rounded-full text-ink-2 hover:bg-hover">{theme === 'dark' ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />}</button>
                </div>
                <main className="mx-auto flex w-full max-w-[360px] flex-1 flex-col justify-center py-8">
                    <div className="mb-8 lg:hidden"><Brand /></div>
                    <h1 className="text-[26px] leading-9 font-semibold tracking-tight text-ink">{title}</h1>
                    {subtitle ? <p className="mt-1 text-[15px] text-ink-3">{subtitle}</p> : null}
                    <div className="mt-6">{children}</div>
                </main>
            </div>
        </div>
    );
}

function Brand({ onAccent = false }: { onAccent?: boolean }) {
    const name = usePage<SharedProps>().props.app?.name || 'Pathology Lab';
    return (
        <p className={`flex items-center gap-3 text-[17px] font-semibold ${onAccent ? '' : 'text-ink'}`}>
            <span className={`grid size-10 place-items-center rounded-xl text-lg ${onAccent ? 'bg-white/20' : 'bg-accent-solid text-white'}`} aria-hidden>{name.slice(0, 1)}</span>{name}
        </p>
    );
}
