import { HelpCircle } from 'lucide-react';
import { useI18n } from '@/lib/i18n';

/** "Where do I find my code?": a small drawing of the printed report with the portal box marked, and four short steps. */
export function CodeHelp({ defaultOpen = false }: { defaultOpen?: boolean }) {
    const { t } = useI18n();
    return (
        <details open={defaultOpen} className="group rounded-2xl bg-surface shadow-sm" data-testid="portal-code-help">
            <summary className="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-[15px] font-medium text-ink [&::-webkit-details-marker]:hidden">
                <HelpCircle className="size-5 shrink-0 text-accent" aria-hidden />
                <span className="flex-1">{t('pt.help.title')}</span>
                <span className="text-ink-3 transition group-open:rotate-180" aria-hidden>⌄</span>
            </summary>
            <div className="flex flex-col gap-3 px-4 pt-1 pb-4">
                <svg viewBox="0 0 240 150" role="img" aria-label={t('pt.help.ill')} className="mx-auto h-auto w-full max-w-[280px] rounded-xl bg-bg p-2" style={{ direction: 'ltr' }}>
                    <rect x="22" y="6" width="196" height="138" rx="6" fill="var(--surface)" stroke="var(--border-strong)" />
                    <rect x="32" y="16" width="62" height="8" rx="2" fill="var(--ink-3)" opacity=".5" />
                    <rect x="32" y="29" width="42" height="5" rx="2" fill="var(--ink-3)" opacity=".3" />
                    <rect x="126" y="14" width="84" height="46" rx="5" fill="var(--accent-soft)" stroke="var(--accent)" strokeWidth="2" />
                    <text x="134" y="28" fontSize="8" fontWeight="700" fill="var(--accent)">{t('pt.help.box')}</text>
                    <text x="134" y="40" fontSize="7" fill="var(--ink-2)">{t('pt.help.user')}: AB12CD</text>
                    <text x="134" y="52" fontSize="7" fill="var(--ink-2)">{t('pt.help.pass')}: ••••••••</text>
                    <text x="32" y="78" fontSize="7" fontWeight="700" fill="var(--ink-2)">{t('pt.help.lines')}</text>
                    {[88, 100, 112, 124].map((y) => <rect key={y} x="32" y={y} width="176" height="5" rx="2" fill="var(--ink-3)" opacity=".2" />)}
                </svg>
                <ol className="list-decimal space-y-1.5 ps-5 text-[15px] leading-6 text-ink-2">
                    <li>{t('pt.help.s1')}</li>
                    <li>{t('pt.help.s2')}</li>
                    <li>{t('pt.help.s3')}</li>
                    <li>{t('pt.help.s4')}</li>
                </ol>
            </div>
        </details>
    );
}
