import { useEffect, useRef, useState, type FormEvent } from 'react';
import { ScanLine } from 'lucide-react';
import { Button } from '@/components/ui';
import { controlClass } from '@/components/ui/Field';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';

/** Barcode scanner / keyboard-wedge input: always focused, Enter submits, field clears for the next tube. */
export function ScanInput({ onScan, busy, label, autoFocus = true }: { onScan: (code: string) => void | Promise<void>; busy?: boolean; label: string; autoFocus?: boolean }) {
    const { t } = useI18n();
    const [code, setCode] = useState('');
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
        <form onSubmit={submit} className="flex items-end gap-2" role="search" aria-label={label}>
            <div className="relative min-w-0 flex-1">
                <label htmlFor="scan-input" className="mb-1.5 block text-[13px] font-medium text-ink-2">{label}</label>
                <ScanLine className="pointer-events-none absolute start-3 bottom-3 size-4 text-ink-3" aria-hidden />
                <input
                    id="scan-input" ref={ref} value={code} onChange={(e) => setCode(e.target.value)} autoComplete="off" inputMode="text" spellCheck={false}
                    placeholder={t('lab.scan.placeholder')} className={cn(controlClass, 'ps-9 font-mono tracking-wide')}
                />
            </div>
            <Button type="submit" variant="primary" loading={busy}>{t('lab.scan.go')}</Button>
        </form>
    );
}
