import type { FormEvent, ReactNode } from 'react';
import { AlertCircle } from 'lucide-react';
import { Button } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

/** Section card header + grid of fields. `cols` = columns from the sm breakpoint up. */
export function FormSection({ title, description, cols = 2, children }: { title?: string; description?: string; cols?: 1 | 2 | 3; children: ReactNode }) {
    return (
        <fieldset className="min-w-0 rounded-2xl bg-surface p-5 shadow-sm sm:p-6">
            {title ? <legend className="sr-only">{title}</legend> : null}
            {title ? (
                <div className="mb-4">
                    <h3 className="text-[15px] font-semibold text-ink" aria-hidden>{title}</h3>
                    {description ? <p className="text-[13px] text-ink-3">{description}</p> : null}
                </div>
            ) : null}
            <div className={cn('grid grid-cols-1 gap-4', cols === 2 && 'sm:grid-cols-2', cols === 3 && 'sm:grid-cols-2 lg:grid-cols-3')}>{children}</div>
        </fieldset>
    );
}

/** Non-field error summary (403, business rule, network) shown at the top of a form. */
export function FormAlert({ message }: { message: string | null | undefined }) {
    if (!message) return null;
    return (
        <p role="alert" className="flex items-start gap-2 rounded-xl bg-danger-soft px-4 py-3 text-[13px] text-danger">
            <AlertCircle className="mt-0.5 size-4 shrink-0" aria-hidden />
            {message}
        </p>
    );
}

/** Standard footer: Cancel / Save with a loading state. Submit by Enter works because it is a real <form>. */
export function Form({ onSubmit, children, submitLabel, processing, onCancel, footerExtra }: {
    onSubmit: () => void;
    children: ReactNode;
    submitLabel?: string;
    processing?: boolean;
    onCancel?: () => void;
    footerExtra?: ReactNode;
}) {
    const { t } = useI18n();
    return (
        <form
            noValidate
            onSubmit={(e: FormEvent) => {
                e.preventDefault();
                onSubmit();
            }}
            className="flex flex-col gap-4"
        >
            {children}
            <div className="flex flex-wrap items-center justify-end gap-2">
                {footerExtra}
                {onCancel ? <Button onClick={onCancel}>{t('common.cancel')}</Button> : null}
                <Button type="submit" variant="primary" loading={processing}>
                    {submitLabel ?? t('common.save')}
                </Button>
            </div>
        </form>
    );
}
