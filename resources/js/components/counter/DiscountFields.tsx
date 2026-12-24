import { useEffect, useState } from 'react';
import { Input, Select } from '@/components/ui';
import { api } from '@/lib/http';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';
import { useMoney } from '@/lib/counter';

export interface DiscountType { key: string; name: string; name_ur: string; mode: 'percent' | 'amount'; value: number; max_percent: number; active: boolean }
export interface DiscountValue { type: string; mode: string; value: string; reason: string }
interface Offer { types: DiscountType[]; limit: { percent: number; amount: number | null } | null }

export const NO_DISCOUNT: DiscountValue = { type: '', mode: 'percent', value: '', reason: '' };

/** What is sent to the server, or null while the choice is not complete. */
export function discountBody(d: DiscountValue): Record<string, unknown> | null {
    if (!(Number(d.value) > 0) || (!d.type && d.reason.trim().length < 3)) return null;
    return { mode: d.mode, value: Number(d.value), type: d.type || undefined, reason: d.reason.trim().length >= 3 ? d.reason.trim() : undefined };
}

/** Pick a kind of discount (its usual size is filled in) or "Other" with a reason. The server checks every limit again. */
export function DiscountFields({ value, onChange, errors = {}, needsApproval }: { value: DiscountValue; onChange: (v: DiscountValue) => void; errors?: Partial<Record<'value' | 'reason', string>>; needsApproval?: boolean }) {
    const { t, locale } = useI18n();
    const money = useMoney();
    const [offer, setOffer] = useState<Offer | null>(null);
    useEffect(() => {
        const ac = new AbortController();
        api.get<{ data: Offer }>('/lab/discount-types', undefined, ac.signal).then((r) => setOffer(r.data)).catch(() => undefined);
        return () => ac.abort();
    }, []);
    const name = (x: DiscountType) => (locale === 'ur' && x.name_ur ? x.name_ur : x.name);
    const type = offer?.types.find((x) => x.key === value.type);
    const free = type !== undefined && type.mode === 'percent' && type.value === 100;
    const over = type !== undefined && value.mode === 'percent' && Number(value.value) > type.max_percent;
    const chip = (on: boolean) => cn('min-h-9 rounded-full border px-3.5 text-[13px] font-medium transition', on ? 'border-accent bg-accent-soft text-accent' : 'border-line text-ink-2 hover:bg-hover');

    return (
        <div className="flex flex-col gap-3" data-testid="discount-fields">
            {offer && offer.types.length > 0 ? (
                <div role="group" aria-label={t('dsc.type')} className="flex flex-wrap gap-1.5">
                    {offer.types.map((x) => (
                        <button key={x.key} type="button" aria-pressed={value.type === x.key} className={chip(value.type === x.key)} data-testid={`disc-${x.key}`}
                            onClick={() => onChange(value.type === x.key ? NO_DISCOUNT : { type: x.key, mode: x.mode, value: String(x.value), reason: '' })}>
                            {name(x)}
                        </button>
                    ))}
                    <button type="button" aria-pressed={value.type === ''} className={chip(value.type === '')} onClick={() => onChange(NO_DISCOUNT)}>{t('dsc.other')}</button>
                </div>
            ) : null}
            {free ? null : (
                <div className="grid grid-cols-[6rem_minmax(0,1fr)] gap-2">
                    <Select label={t('cn.disc.mode')} value={value.mode} onChange={(e) => onChange({ ...value, mode: e.target.value })} options={[{ value: 'percent', label: '%' }, { value: 'amount', label: t('cn.disc.amount') }]} />
                    <Input label={type && type.max_percent < 100 ? `${t('cn.disc.value')} (${t('dsc.upTo', { pct: type.max_percent })})` : t('cn.disc.value')} inputMode="decimal" dir="ltr" value={value.value} data-testid="disc-value"
                        onChange={(e) => onChange({ ...value, value: e.target.value.replace(/[^\d.]/g, '') })} error={over && type ? t('dsc.overType', { name: name(type), pct: type.max_percent }) : errors.value} />
                </div>
            )}
            <Input label={type ? t('dsc.note') : t('cn.disc.reason')} required={!type && Number(value.value) > 0} value={value.reason} maxLength={255} onChange={(e) => onChange({ ...value, reason: e.target.value })} error={errors.reason} />
            {offer === null ? null : offer.limit === null ? <p className="text-xs text-ink-3">{t('cn.disc.selfApprove')}</p> : (
                <p className="text-xs text-ink-3">{offer.limit.percent <= 0 ? t('cn.disc.limitNone') : offer.limit.amount === null ? t('cn.disc.limit', { pct: offer.limit.percent }) : t('dsc.limitAmount', { pct: offer.limit.percent, amount: money(offer.limit.amount) })}</p>
            )}
            {needsApproval ? <p role="status" className="rounded-lg bg-warning-soft px-3 py-2 text-[13px] text-warning" data-testid="needs-approval">{t('cn.disc.needsApproval')}</p> : null}
        </div>
    );
}
