import { useI18n } from '@/lib/i18n';
import { usePrintStamp } from '@/components/print/usePrintStamp';

interface Props {
    /** Optional explanatory note in a bordered box (basis of the report, rounding, ...). */
    note?: string;
    /** Prepared / Checked / Authorized row. Pass labels to override (for example Technologist, Pathologist), or `false` to omit. */
    signatures?: readonly string[] | false;
}

/** Print-only end-of-report block: note, "Printed on {time in lab timezone} by {user}" with a page note, and the signature row. */
export function PrintFooter({ note, signatures }: Props) {
    const { t } = useI18n();
    const s = usePrintStamp();
    const labels = signatures === false ? [] : (signatures ?? [t('print.sig.prepared'), t('print.sig.checked'), t('print.sig.authorized')]);
    return (
        <div className="print-only print-keep" data-testid="print-footer">
            {note ? <p className="print-note mt-3">{note}</p> : null}
            <p className="print-foot">{s.footer} · {t('print.pageNote')}</p>
            {labels.length ? (
                <div className="print-sign" data-testid="print-signatures">
                    {labels.map((l) => (
                        <div key={l}>{l}</div>
                    ))}
                </div>
            ) : null}
        </div>
    );
}
