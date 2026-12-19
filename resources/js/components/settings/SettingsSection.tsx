import type { HTMLAttributes, ReactNode } from 'react';
import { Button, Card } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

/** One topic = one card: title and helper text on the left, the controls on the right (stacked on small screens). `flush` drops the padding for tables and lists. */
export function SettingsSection({ title, description, children, flush, className, ...rest }: { title: string; description?: string; children: ReactNode; flush?: boolean; className?: string } & Omit<HTMLAttributes<HTMLDivElement>, 'title'>) {
    return (
        <Card className={cn('grid gap-x-10 gap-y-4 p-6 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]', flush && 'p-0', className)} {...rest}>
            <div className={cn(flush && 'px-6 pt-6 lg:pb-6')}>
                <h3 className="text-[16px] leading-6 font-semibold tracking-tight text-ink">{title}</h3>
                {description ? <p className="mt-1 text-[13px] text-ink-3">{description}</p> : null}
            </div>
            <div className={cn('min-w-0', flush && 'px-6 pb-6 lg:py-6 lg:ps-0')}>{children}</div>
        </Card>
    );
}

/** A labelled on/off line: text left, control right. Stack several inside a section with `divide-y`. */
export function SettingRow({ title, hint, control, children }: { title: string; hint?: string; control: ReactNode; children?: ReactNode }) {
    return (
        <div className="flex items-start justify-between gap-4">
            <div className="min-w-0">
                <p className="text-[15px] font-medium text-ink">{title}</p>
                {hint ? <p className="mt-0.5 text-[13px] text-ink-3">{hint}</p> : null}
                {children}
            </div>
            <div className="shrink-0 pt-0.5">{control}</div>
        </div>
    );
}

/** Appears (sticks to the bottom of the screen) only while there is something unsaved. */
export function SaveBar({ dirty, busy, onSave, onDiscard, saveTestId = 'save-bar-save' }: { dirty: boolean; busy?: boolean; onSave: () => void; onDiscard: () => void; saveTestId?: string }) {
    const { t } = useI18n();
    if (!dirty) return null;
    return (
        <div role="status" data-testid="save-bar" className="glass sticky bottom-4 z-20 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line px-4 py-3 shadow-lg">
            <p className="text-[14px] font-medium text-ink">{t('ui.set.unsaved')}</p>
            <div className="flex gap-2">
                <Button variant="ghost" onClick={onDiscard} disabled={busy}>{t('ui.set.discard')}</Button>
                <Button variant="primary" loading={busy} onClick={onSave} data-testid={saveTestId}>{t('ui.set.save')}</Button>
            </div>
        </div>
    );
}
