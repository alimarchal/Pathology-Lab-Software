import { useCallback, useEffect, useRef, useState } from 'react';
import { Check, Languages, Moon, Sun } from 'lucide-react';
import { cn } from '@/lib/cn';
import { useTheme } from '@/lib/theme';
import { post, setCsrf } from './api';
import { applyLocale, useT, type Locale } from './i18n';
import type { Key } from './strings.en';
import Branding from './steps/Branding';
import Company from './steps/Company';
import Database from './steps/Database';
import Finish from './steps/Finish';
import Install from './steps/Install';
import Integrations from './steps/Integrations';
import Requirements from './steps/Requirements';
import Terms from './steps/Terms';
import Welcome from './steps/Welcome';
import type { Payload, StepKey } from './types';

export default function App({ boot }: { boot: Payload }) {
    const [s, setS] = useState<Payload>(boot);
    const [view, setView] = useState<StepKey>(boot.unlocked ? boot.current : 'welcome');
    const { t, locale } = useT();
    const { theme, toggle } = useTheme();
    const main = useRef<HTMLElement>(null);

    useEffect(() => {
        setCsrf(boot.csrf);
        applyLocale(boot.locale);
    }, [boot]);

    // keep the CSRF token and server truth in sync, but never move the step the person is looking at
    const merge = useCallback((p: Partial<Payload>) => {
        if (p.csrf) setCsrf(p.csrf);
        setS((old) => ({ ...old, ...p, current: p.current ?? old.current }));
        if (p.unlocked && p.current && p.done?.length === 0) setView(p.current);
    }, []);

    const steps = s.steps;
    const idx = steps.indexOf(view);
    const prev = idx > 0 ? (steps[idx - 1] ?? null) : null;
    const next = idx < steps.length - 1 ? (steps[idx + 1] ?? null) : null;

    const go = useCallback((step: StepKey) => {
        setView(step);
        void post<Payload>('back', { step }).then((p) => merge(p)).catch(() => undefined);
        requestAnimationFrame(() => {
            window.scrollTo({ top: 0 });
            document.getElementById('step-title')?.focus({ preventScroll: true });
        });
    }, [merge]);

    const setLocale = (l: Locale) => {
        applyLocale(l);
        setS((o) => ({ ...o, locale: l }));
        void post<Payload>('locale', { locale: l }).catch(() => undefined);
    };

    const reachable = (step: StepKey) => step === view || s.done.includes(step) || steps.slice(0, steps.indexOf(step)).every((x) => s.done.includes(x));
    const props = { s, merge, go, prev, next };

    return (
        <div className="min-h-screen">
            <header className="border-b border-line bg-surface/80 backdrop-blur print:hidden">
                <div className="mx-auto flex max-w-[1040px] items-center gap-3 px-4 py-3 sm:px-6">
                    <div className="grid size-9 shrink-0 place-items-center rounded-[11px] bg-accent-solid text-base font-semibold text-white shadow-sm" aria-hidden>P</div>
                    <div className="min-w-0 flex-1">
                        <p className="truncate text-[15px] leading-5 font-semibold text-ink">{t('app.title')}</p>
                        <p className="truncate text-xs text-ink-3">{t('app.install')} · v{s.version}</p>
                    </div>
                    <button type="button" onClick={() => setLocale(locale === 'en' ? 'ur' : 'en')} className="inline-flex h-9 items-center gap-1.5 rounded-full px-3 text-sm font-medium text-ink-2 hover:bg-hover" title={t('common.language')} data-testid="lang-toggle">
                        <Languages className="size-4" aria-hidden />
                        {locale === 'en' ? 'اردو' : 'English'}
                    </button>
                    <button type="button" onClick={toggle} aria-label={t('common.theme')} className="grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover">
                        {theme === 'dark' ? <Sun className="size-[18px]" aria-hidden /> : <Moon className="size-[18px]" aria-hidden />}
                    </button>
                </div>
            </header>

            <div className="mx-auto max-w-[1040px] px-4 pt-6 sm:px-6 print:hidden">
                <nav aria-label={t('common.progress')}>
                    <p className="mb-2 text-[13px] font-medium text-ink-3 lg:hidden" data-testid="step-counter">
                        {t('common.step_of', { n: idx + 1, total: steps.length })} · <span className="text-ink">{t(`step.${view}` as Key)}</span>
                    </p>
                    <div className="mb-3 h-1.5 overflow-hidden rounded-full bg-active lg:hidden" role="progressbar" aria-valuemin={1} aria-valuemax={steps.length} aria-valuenow={idx + 1}>
                        <div className="h-full rounded-full bg-accent-solid transition-all" style={{ width: `${((idx + 1) / steps.length) * 100}%` }} />
                    </div>
                    <ol className="hidden items-start lg:flex">
                        {steps.map((step, i) => {
                            const done = s.done.includes(step);
                            const current = step === view;
                            const ok = s.unlocked && reachable(step);
                            return (
                                <li key={step} className={cn('flex min-w-0 flex-1 items-start', i === steps.length - 1 && 'flex-none')}>
                                    <button type="button" disabled={!ok || current} aria-current={current ? 'step' : undefined} onClick={() => go(step)} className="group flex w-[88px] shrink-0 flex-col items-center gap-1.5 text-center disabled:cursor-default" data-step={step}>
                                        <span className={cn('grid size-8 place-items-center rounded-full text-[13px] font-semibold transition', current ? 'bg-accent-solid text-white shadow-sm' : done ? 'bg-success-soft text-success' : 'bg-active text-ink-3')}>
                                            {done && !current ? <Check className="size-4" strokeWidth={3} aria-hidden /> : i + 1}
                                        </span>
                                        <span className={cn('text-[12px] leading-4', current ? 'font-semibold text-ink' : 'text-ink-3')}>{t(`step.${step}` as Key)}</span>
                                    </button>
                                    {i < steps.length - 1 ? <span className={cn('mt-4 h-0.5 flex-1 rounded-full', done ? 'bg-success/40' : 'bg-active')} aria-hidden /> : null}
                                </li>
                            );
                        })}
                    </ol>
                </nav>
            </div>

            <main ref={main} className="mx-auto max-w-[1040px] px-4 pt-4 pb-16 sm:px-6 print:max-w-none print:p-0" id="main">
                <div className="rounded-3xl bg-surface p-5 shadow-md sm:p-8 print:bg-white print:p-0 print:shadow-none" key={view}>
                    {view === 'welcome' || !s.unlocked ? <Welcome {...props} setLocale={setLocale} /> : null}
                    {s.unlocked && view === 'terms' ? <Terms {...props} /> : null}
                    {s.unlocked && view === 'requirements' ? <Requirements {...props} /> : null}
                    {s.unlocked && view === 'database' ? <Database {...props} /> : null}
                    {s.unlocked && view === 'install' ? <Install {...props} /> : null}
                    {s.unlocked && view === 'company' ? <Company {...props} /> : null}
                    {s.unlocked && view === 'branding' ? <Branding {...props} /> : null}
                    {s.unlocked && view === 'integrations' ? <Integrations {...props} /> : null}
                    {s.unlocked && view === 'finish' ? <Finish {...props} /> : null}
                </div>
            </main>
        </div>
    );
}
