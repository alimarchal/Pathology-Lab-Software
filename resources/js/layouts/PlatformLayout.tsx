import type { ReactNode } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Building2, Gauge, LogOut } from 'lucide-react';
import { FlashBridge } from '@/components/shell/FlashBridge';
import { Button } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import type { SharedProps } from '@/types/shared';

/** Small shell for the platform console: two nav entries, the signed-in admin and sign out. Prints the page's only h1, like AppLayout. No tenant sidebar, no branch switcher. */
export default function PlatformLayout({ title, subtitle, actions, narrow, children }: { title: string; subtitle?: ReactNode; actions?: ReactNode; narrow?: boolean; children: ReactNode }) {
    const { props, url } = usePage<SharedProps>();
    const { t } = useI18n();
    return (
        <div className="min-h-screen">
            <Head title={title} />
            <FlashBridge />
            <a href="#main" className="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-[80] focus:rounded-lg focus:bg-surface focus:px-3 focus:py-2 focus:text-sm focus:shadow-md">{t('shell.skip')}</a>
            <header className="glass sticky top-0 z-20 flex h-14 items-center gap-2 sm:gap-4 border-b border-line px-4 sm:px-6 lg:px-8">
                <span className="max-w-[40vw] truncate text-[15px] font-semibold tracking-tight text-ink max-sm:sr-only">{props.app.name}</span>
                <nav aria-label={t('qa.pf.title')} className="flex items-center gap-1">
                    <Link href="/platform" aria-current={!url.startsWith('/platform/usage') ? 'page' : undefined} className={`inline-flex h-9 items-center gap-2 rounded-full px-3 text-[14px] min-[421px]:px-3.5 font-medium text-ink focus-visible:outline-2 focus-visible:outline-accent ${url.startsWith('/platform/usage') ? 'hover:bg-hover' : 'bg-active'}`}>
                        <Building2 className="size-4" aria-hidden /><span className="max-[420px]:sr-only">{t('qa.pf.nav')}</span>
                    </Link>
                    <Link href="/platform/usage" aria-current={url.startsWith('/platform/usage') ? 'page' : undefined} className={`inline-flex h-9 items-center gap-2 rounded-full px-3 text-[14px] min-[421px]:px-3.5 font-medium text-ink focus-visible:outline-2 focus-visible:outline-accent ${url.startsWith('/platform/usage') ? 'bg-active' : 'hover:bg-hover'}`} data-testid="nav-usage">
                        <Gauge className="size-4" aria-hidden /><span className="max-[420px]:sr-only">{t('pt.nav.usage')}</span>
                    </Link>
                </nav>
                <div className="flex-1" />
                <span className="hidden text-[13px] text-ink-2 sm:inline">{props.auth?.user.email}</span>
                <Button size="sm" variant="ghost" icon={<LogOut className="size-4" aria-hidden />} onClick={() => router.post('/logout')} data-testid="platform-logout"><span className="max-[420px]:sr-only">{t('qa.pf.signOut')}</span></Button>
            </header>
            <main id="main" tabIndex={-1} className="mx-auto max-w-[1280px] px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
                <div className={narrow ? 'max-w-3xl' : undefined}>
                    <div className="mb-6 flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0">
                            <h1 className="text-[22px] leading-8 font-semibold tracking-tight text-ink">{title}</h1>
                            {subtitle ? <p className="mt-0.5 text-[14px] text-ink-3">{subtitle}</p> : null}
                        </div>
                        {actions ? <div className="flex flex-wrap items-center gap-2">{actions}</div> : null}
                    </div>
                    {children}
                </div>
            </main>
        </div>
    );
}
