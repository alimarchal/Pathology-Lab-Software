import { forwardRef, useId, type InputHTMLAttributes } from 'react';
import { Field, controlClass, describe, Input, type FieldMeta } from '@/components/ui';
import { cn } from '@/lib/cn';

type Native = Omit<InputHTMLAttributes<HTMLInputElement>, 'value' | 'onChange' | 'type'>;

/** `YYYY-MM-DD` date. Native picker (best on phones and in labs with old PCs); value is the ISO string Laravel expects. */
export const DateField = forwardRef<HTMLInputElement, Native & FieldMeta & { value: string; onChange: (v: string) => void }>(function DateField({ value, onChange, ...rest }, ref) {
    return <Input ref={ref} type="date" value={value} onChange={(e) => onChange(e.target.value)} {...rest} />;
});

/** `HH:MM` time. */
export const TimeField = forwardRef<HTMLInputElement, Native & FieldMeta & { value: string; onChange: (v: string) => void }>(function TimeField({ value, onChange, ...rest }, ref) {
    return <Input ref={ref} type="time" value={value} onChange={(e) => onChange(e.target.value)} {...rest} />;
});

/** `YYYY-MM-DDTHH:MM` local date-time. */
export const DateTimeField = forwardRef<HTMLInputElement, Native & FieldMeta & { value: string; onChange: (v: string) => void }>(function DateTimeField({ value, onChange, ...rest }, ref) {
    return <Input ref={ref} type="datetime-local" value={value} onChange={(e) => onChange(e.target.value)} {...rest} />;
});

/** Normalise user typing to a plain decimal string: digits and one dot, max `decimals` decimals. */
export function sanitizeDecimal(raw: string, decimals = 2): string {
    const cleaned = raw.replace(/,/g, '').replace(/[^\d.]/g, '');
    const [int = '', ...rest] = cleaned.split('.');
    return rest.length ? `${int}.${rest.join('').slice(0, decimals)}` : int;
}

interface MoneyProps extends Native, FieldMeta {
    /** Plain decimal string, e.g. "1250.50" (what the API wants). */
    value: string;
    onChange: (value: string) => void;
    currency?: string;
    decimals?: number;
}

/** Money input: typing is sanitised, blur pads to 2 decimals. Emits "1250.50" - never a float. */
export const MoneyInput = forwardRef<HTMLInputElement, MoneyProps>(function MoneyInput({ label, hint, error, required, value, onChange, currency = 'PKR', decimals = 2, id, className, ...rest }, ref) {
    const auto = useId();
    const fieldId = id ?? auto;
    const pad = (v: string) => (v === '' ? '' : Number(v).toFixed(decimals));
    return (
        <Field id={fieldId} label={label} hint={hint} error={error} required={required}>
            <div className="relative">
                <span className="pointer-events-none absolute start-3 top-1/2 -translate-y-1/2 text-xs font-medium text-ink-3" dir="ltr">{currency}</span>
                <input
                    ref={ref}
                    id={fieldId}
                    inputMode="decimal"
                    autoComplete="off"
                    dir="ltr"
                    value={value}
                    required={required}
                    onChange={(e) => onChange(sanitizeDecimal(e.target.value, decimals))}
                    onBlur={() => onChange(pad(value))}
                    {...describe(fieldId, error, hint)}
                    className={cn(controlClass, 'ps-12 text-end tabular-nums', className)}
                    {...rest}
                />
            </div>
        </Field>
    );
});

/** Pakistani-style grouping `0300-1234567`; international `+92...` numbers keep their digits. */
export function formatPhone(raw: string): string {
    const plus = raw.trim().startsWith('+');
    const d = raw.replace(/\D/g, '');
    if (plus) return `+${d}`;
    if (d.length <= 4) return d;
    return `${d.slice(0, 4)}-${d.slice(4, 11)}`;
}

/** Phone input: tel keyboard, auto-grouped, validated against the backend pattern `[0-9+-() ]{7,30}`. */
export const PhoneInput = forwardRef<HTMLInputElement, Native & FieldMeta & { value: string; onChange: (v: string) => void }>(function PhoneInput({ value, onChange, ...rest }, ref) {
    return <Input ref={ref} type="tel" inputMode="tel" autoComplete="tel" dir="ltr" placeholder="0300-1234567" value={value} onChange={(e) => onChange(formatPhone(e.target.value))} {...rest} />;
});

