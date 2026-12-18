import { Fragment, type ReactNode } from 'react';
import { t, type MessageKey } from '@/lib/i18n';

/** Unicode left-to-right isolate: keeps digits and separators of a phone number or amount in reading order inside RTL (Urdu) text. */
export const ltr = (s: string): string => `\u2066${s}\u2069`;

const MARK = (i: number) => `\u0001${i}\u0001`;

/**
 * Translate a message and render the listed variables as LTR-isolated `<bdi>` elements, so "0300-1234567" or "Rs 1,250" never flips
 * inside Urdu text. Use for phone numbers, amounts, MRNs and dates that are interpolated into a sentence.
 */
export function tIso(key: MessageKey, vars: Record<string, string | number>, isolated: ReadonlyArray<string>): ReactNode {
    const marked: Record<string, string | number> = { ...vars };
    isolated.forEach((name, i) => {
        marked[name] = MARK(i);
    });
    const parts = t(key, marked).split(/\u0001(\d+)\u0001/);
    return (
        <>
            {parts.map((p, i) =>
                i % 2 === 1 ? (
                    <bdi key={i} dir="ltr" className="ltr-iso">{String(vars[isolated[Number(p)] ?? ''] ?? '')}</bdi>
                ) : (
                    <Fragment key={i}>{p}</Fragment>
                ),
            )}
        </>
    );
}
