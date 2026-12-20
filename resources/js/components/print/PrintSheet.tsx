import type { ReactNode } from 'react';
import { PrintHeader } from '@/components/print/PrintHeader';
import { PrintFooter } from '@/components/print/PrintFooter';

interface Props {
    title: string;
    filters?: ReadonlyArray<{ label: string; value: string }>;
    note?: string;
    signatures?: readonly string[] | false;
    children: ReactNode;
}

/** Wrap a report body: print header above, footer (note, printed-by stamp, signatures) below. On screen only the children show. */
export function PrintSheet({ title, filters, note, signatures, children }: Props) {
    return (
        <>
            <PrintHeader title={title} filters={filters} />
            {children}
            <PrintFooter note={note} signatures={signatures} />
        </>
    );
}
