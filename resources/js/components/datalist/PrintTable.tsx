import { PrintHeader } from '@/components/print/PrintHeader';
import { PrintFooter } from '@/components/print/PrintFooter';
import { nodeText } from '@/components/datalist/nodeText';
import type { ActiveFilter, DataListColumn } from '@/components/datalist/types';

export function cellText<T>(col: DataListColumn<T>, row: T): string {
    const v = col.value ? col.value(row) : nodeText(col.cell(row));
    return v === null || v === undefined ? '' : String(v);
}

interface Props<T> {
    title: string;
    columns: ReadonlyArray<DataListColumn<T>>;
    rows: ReadonlyArray<T>;
    rowKey: (row: T) => string;
    filters: ReadonlyArray<ActiveFilter>;
}

/**
 * Print-only rendering of the visible columns and loaded rows (all of them: no scroll container, no card layout). Header row repeats on
 * every page (`thead { display: table-header-group }`), rows never split (`break-inside: avoid`), long text wraps. Hidden on screen.
 */
export function PrintTable<T>({ title, columns, rows, rowKey, filters }: Props<T>) {
    return (
        <div className="print-only print-scope" data-testid="print-area">
            <PrintHeader title={title} filters={filters} />
            <table className="print-table print-only">
                <thead>
                    <tr>
                        {columns.map((c) => (
                            <th key={c.key} scope="col" className={c.align === 'end' ? 'num' : undefined}>{c.header}</th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={rowKey(row)}>
                            {columns.map((c) => (
                                <td key={c.key} className={c.align === 'end' ? 'num' : undefined}>{cellText(c, row)}</td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
            <PrintFooter />
        </div>
    );
}
