import type { ReactNode } from 'react';
import { Badge, Card } from '@/components/ui';
import { CLAIM_TONE, amount } from '@/lib/insurance';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';

/** Money, always left-to-right and aligned on digits. */
export function Money({ v, strong }: { v: string | number | null | undefined; strong?: boolean }) {
    return <bdi dir="ltr" className={cn('tabular-nums', strong && 'font-semibold')}>{amount(v)}</bdi>;
}

export function Day({ v }: { v: string | null | undefined }) {
    return <bdi>{v ? formatDate(v) : '-'}</bdi>;
}

export function StatusBadge({ status }: { status: string }) {
    const { t } = useI18n();
    return <Badge tone={CLAIM_TONE[status] ?? 'neutral'} dot>{t(`ins.status.${status}` as MessageKey)}</Badge>;
}

export interface Col<T> {
    key: string;
    header: string;
    cell: (row: T) => ReactNode;
    end?: boolean;
    /** Shown as the card title on phones. */
    primary?: boolean;
}

/** A table from md up, stacked cards on phones, so nothing ever scrolls sideways. */
export function Rows<T>({ cols, rows, rowKey, onOpen, label }: { cols: ReadonlyArray<Col<T>>; rows: ReadonlyArray<T>; rowKey: (r: T) => string; onOpen?: (r: T) => void; label: string }) {
    const primary = cols.find((c) => c.primary) ?? cols[0]!;
    const rest = cols.filter((c) => c !== primary);
    const open = (r: T) => (onOpen ? () => onOpen(r) : undefined);
    return (
        <>
            <div className="hidden md:block print:block">
                <table className="print-table w-full border-separate border-spacing-0 text-[13px] print:border-collapse" aria-label={label}>
                    <thead>
                        <tr>
                            {cols.map((c) => (
                                <th key={c.key} scope="col" className={cn('border-b border-line px-3 py-2.5 text-xs font-medium tracking-wide text-ink-3 first:ps-6 last:pe-6', c.end ? 'text-end' : 'text-start')}>{c.header}</th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((r) => (
                            <tr key={rowKey(r)} onClick={open(r)} className={cn('group hover:bg-hover', onOpen && 'cursor-pointer')}>
                                {cols.map((c) => (
                                    <td key={c.key} className={cn('border-b border-line px-3 py-2.5 align-middle break-words text-ink group-last:border-0 first:ps-6 last:pe-6', c.end && 'text-end')}>{c.cell(r)}</td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <ul className="divide-y divide-line md:hidden print:hidden" aria-label={label}>
                {rows.map((r) => (
                    <li key={rowKey(r)} className="px-4 py-3" onClick={open(r)}>
                        <div className="mb-1.5 text-[14px] font-semibold text-ink">{primary.cell(r)}</div>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-[13px]">
                            {rest.map((c) => (
                                <div key={c.key} className="contents">
                                    <dt className="text-ink-3">{c.header}</dt>
                                    <dd className="min-w-0 text-end break-words">{c.cell(r)}</dd>
                                </div>
                            ))}
                        </dl>
                    </li>
                ))}
            </ul>
        </>
    );
}

/** Heading, then one card. Tables run to the card's edge; `padded` is for text and fact lists. */
export function Section({ title, action, padded, children }: { title: string; action?: ReactNode; padded?: boolean; children: ReactNode }) {
    return (
        <section className="mb-6">
            <div className="mb-2 flex min-h-8 flex-wrap items-center justify-between gap-2 px-1">
                <h2 className="text-[15px] font-semibold text-ink">{title}</h2>
                {action}
            </div>
            <Card className={cn('overflow-hidden', padded && 'px-4 py-4 sm:px-6')}>{children}</Card>
        </section>
    );
}

/** Label over value, in columns: the key facts of a detail page. */
export function Facts({ items }: { items: ReadonlyArray<{ label: string; value: ReactNode }> }) {
    return (
        <dl className="grid grid-cols-2 gap-x-6 gap-y-3 text-[14px] md:grid-cols-3 xl:grid-cols-4">
            {items.map((i) => (
                <div key={i.label} className="min-w-0">
                    <dt className="text-[12px] text-ink-3">{i.label}</dt>
                    <dd className="break-words text-ink">{i.value}</dd>
                </div>
            ))}
        </dl>
    );
}
