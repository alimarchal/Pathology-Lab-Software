import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { ScanLine } from 'lucide-react';
import { Button } from '@/components/ui';
import { controlClass } from '@/components/ui/Field';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

/** Barcode scanner / keyboard-wedge input: always focused, Enter submits, field clears for the next tube. `action` names the button (Receive, Find). */
export function ScanInput({ onScan, busy, label, action, autoFocus = true }: { onScan: (code: string) => void | Promise<void>; busy?: boolean; label: string; action?: string; autoFocus?: boolean }) {
    const { t } = useI18n();
    const [code, setCode] = useState('');
    const id = useId();
    const ref = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (autoFocus) ref.current?.focus();
    }, [autoFocus]);
    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const v = code.trim();
        if (!v) return;
        setCode('');
        await onScan(v);
        ref.current?.focus();
    };
    return (
        <form onSubmit={submit} className="flex flex-wrap items-center gap-x-4 gap-y-2" role="search" aria-label={label}>
            <label htmlFor={id} className="text-[14px] font-medium text-ink max-sm:w-full">{label}</label>
            <div className="flex min-w-0 flex-1 items-center gap-2">
                <div className="relative min-w-0 flex-1">
                    <ScanLine className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                    <input
                        id={id} ref={ref} value={code} onChange={(e) => setCode(e.target.value)} autoComplete="off" inputMode="text" spellCheck={false}
                        placeholder={t('lab.scan.placeholder')} className={cn(controlClass, 'ps-9 font-mono tracking-wide')}
                    />
                </div>
                <Button type="submit" loading={busy}>{action ?? t('lab.scan.go')}</Button>
            </div>
        </form>
    );
}
