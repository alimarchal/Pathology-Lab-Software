import { useI18n } from '@/lib/i18n';
import { usePrintStamp } from '@/components/print/usePrintStamp';

interface Props {
    title: string;
    /** [label, value] pairs (period, branch, status ...) printed as a dotted meta table under the title. */
    filters?: ReadonlyArray<{ label: string; value: string }>;
}

/**
 * Print-only page header: lab name + branch (from the company / branch shared props, never hard-coded) left, print date and weekday right,
 * heavy rule, report title, then the filter/period meta table. Hidden on screen.
 */
export function PrintHeader({ title, filters = [] }: Props) {
    const { t } = useI18n();
    const s = usePrintStamp();
    return (
        <div className="print-only print-head" data-testid="print-head">
            <div className="ph-top">
                <div>
                    <p className="ph-lab">{s.lab}</p>
                    {s.branch ? <p className="ph-branch">{s.branch}</p> : null}
                </div>
                <div className="ph-date">{s.dateLine}</div>
            </div>
            <h1>{title}</h1>
            <table className="ph-meta" data-testid="print-filters">
                <tbody>
                    {filters.length ? (
                        filters.map((f) => (
                            <tr key={f.label}>
                                <td>{f.label}</td>
                                <td>{f.value}</td>
                            </tr>
                        ))
                    ) : (
                        <tr>
                            <td>{t('print.filters')}</td>
                            <td>{t('print.noFilters')}</td>
                        </tr>
                    )}
                </tbody>
            </table>
        </div>
    );
}
