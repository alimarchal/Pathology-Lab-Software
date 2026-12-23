import { Check } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

export type OrderStep = 1 | 2 | 3;

/** The three steps of a counter order (patient, tests, pay). Information only: it shows where the receptionist is, it never blocks. */
export function StepBar({ step }: { step: OrderStep }) {
    const { t } = useI18n();
    const items = [
        { n: 1 as const, label: t('ux.step.patient') },
        { n: 2 as const, label: t('ux.step.tests') },
        { n: 3 as const, label: t('ux.step.pay') },
    ];
    return (
        <nav aria-label={t('ux.step.label')} className="no-print" data-testid="order-steps">
            <ol className="flex items-center gap-1.5 sm:gap-2">
                {items.map((s, i) => {
                    const done = s.n < step;
                    const current = s.n === step;
                    return (
                        <li key={s.n} className="flex items-center gap-1.5 sm:gap-2" aria-current={current ? 'step' : undefined} data-step={s.n} data-state={done ? 'done' : current ? 'current' : 'todo'}>
                            <span className={cn('grid size-5 shrink-0 place-items-center rounded-full text-[11px] font-semibold', done ? 'bg-success-soft text-success' : current ? 'bg-accent-solid text-white' : 'bg-active text-ink-2')}>
                                {done ? <Check className="size-3" aria-hidden /> : s.n}
                            </span>
                            <span className={cn('text-[13px]', current ? 'font-semibold text-ink' : 'text-ink-2')}>
                                <span className="sr-only">{t('ux.step.of', { n: s.n })}: </span>{s.label}
                            </span>
                            {i < items.length - 1 ? <span className="h-px w-4 bg-line sm:w-8" aria-hidden /> : null}
                        </li>
                    );
                })}
            </ol>
        </nav>
    );
}
