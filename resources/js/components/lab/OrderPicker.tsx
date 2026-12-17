import { useEffect, useRef, useState } from 'react';
import { Input } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { api } from '@/lib/http';
import { cn } from '@/lib/cn';

interface OrderHit {
    id: string;
    order_no: string;
    patient: string;
    mrn: string;
    items: Array<{ id: string; name: string; code: string; has_parameter: boolean }>;
}

export interface OrderChoice {
    orderId: string;
    orderItemId: string | null;
}

interface Props {
    /** When set, lines that do not contain this parameter are flagged and cannot be chosen (queue accept). */
    parameterId?: string | null;
    /** A picture may be linked to the order alone; a value must name a line. */
    requireLine: boolean;
    value: OrderChoice | null;
    onChange: (v: OrderChoice | null) => void;
}

/** Find an order by order number or sample barcode and pick the test line (keyboard: type, Tab to the list, arrows + Space). */
export function OrderPicker({ parameterId, requireLine, value, onChange }: Props) {
    const { t } = useI18n();
    const [q, setQ] = useState('');
    const [hits, setHits] = useState<OrderHit[] | null>(null);
    const seq = useRef(0);

    useEffect(() => {
        if (q.trim().length < 3) {
            setHits(null);
            return;
        }
        const mine = ++seq.current;
        const timer = window.setTimeout(() => {
            api.get<{ data: OrderHit[] }>('/lab/analyzer/order-lookup', { q: q.trim(), parameter_id: parameterId ?? undefined })
                .then((r) => { if (mine === seq.current) setHits(r.data); })
                .catch(() => { if (mine === seq.current) setHits([]); });
        }, 250);
        return () => window.clearTimeout(timer);
    }, [q, parameterId]);

    return (
        <div className="flex flex-col gap-3" data-testid="order-picker">
            <Input label={t('an.pick.search')} value={q} onChange={(e) => { setQ(e.target.value); onChange(null); }} hint={t('an.pick.searchHint')} autoComplete="off" data-testid="order-picker-q" />
            {hits !== null && hits.length === 0 ? <p className="text-[13px] text-ink-3">{t('an.pick.empty')}</p> : null}
            {hits?.map((o) => (
                <fieldset key={o.id} className="rounded-xl border border-line p-3">
                    <legend className="px-1 text-[13px] font-semibold text-ink"><span className="ltr-iso">{o.order_no}</span> · {o.patient}</legend>
                    {!requireLine ? (
                        <label className={cn('flex items-center gap-2 py-1 text-sm', value?.orderId === o.id && value.orderItemId === null && 'font-semibold')}>
                            <input type="radio" name="picker" className="size-[18px] accent-[var(--accent)]" checked={value?.orderId === o.id && value.orderItemId === null} onChange={() => onChange({ orderId: o.id, orderItemId: null })} />
                            {o.order_no}
                        </label>
                    ) : null}
                    {o.items.map((i) => {
                        const ok = !parameterId || i.has_parameter;
                        return (
                            <label key={i.id} className={cn('flex items-center gap-2 py-1 text-sm', !ok && 'opacity-60')}>
                                <input type="radio" name="picker" disabled={!ok} className="size-[18px] accent-[var(--accent)]" checked={value?.orderItemId === i.id} onChange={() => onChange({ orderId: o.id, orderItemId: i.id })} data-testid={`picker-line-${i.code}`} />
                                <span>{i.name} <span className="ltr-iso text-ink-3">{i.code}</span>{!ok ? <span className="ms-2 text-[12px] text-ink-3">{t('an.pick.noParam')}</span> : null}</span>
                            </label>
                        );
                    })}
                </fieldset>
            ))}
        </div>
    );
}
