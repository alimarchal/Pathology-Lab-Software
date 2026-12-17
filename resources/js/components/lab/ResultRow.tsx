import { memo, useSyncExternalStore } from 'react';
import { Bot, History, PhoneCall, Pencil } from 'lucide-react';
import { Popover } from '@/components/ui';
import { controlClass } from '@/components/ui/Field';
import { FlagWord } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { rowKey, type SheetStore } from '@/lib/lab/sheetStore';
import type { SheetRow, SheetSection } from '@/lib/lab/types';

interface Props {
    store: SheetStore;
    section: SheetSection;
    row: SheetRow;
    canAmend: boolean;
    onCall: (resultId: string, name: string) => void;
    onAmend: (resultId: string, name: string, value: string, critical: boolean) => void;
}

const sourceKey = { analyzer: 'lab.source.analyzer', imported: 'lab.source.imported' } as const;

/** One parameter row. Subscribes to its own key only: typing re-renders this row, never the other 100. */
export const ResultRow = memo(function ResultRow({ store, section, row, canAmend, onCall, onAmend }: Props) {
    const { t } = useI18n();
    const key = rowKey(section.order_item_id, row.parameter_id);
    const s = useSyncExternalStore(store.subscribe(key), () => store.get(key));
    if (!s) return null;
    const editable = Boolean(row.editable) && !row.is_calculated;
    const placeholder = row.options?.length ? row.options.map((o) => o.label).slice(0, 4).join(' / ') : '';
    const ref = row.reference?.text ?? '';
    const abnormal = s.flag && s.flag !== 'normal';
    const analyzer = s.source === 'analyzer' || s.source === 'imported';

    return (
        <tr className={cn('border-t border-line align-middle even:bg-[color-mix(in_srgb,var(--text-3)_5%,transparent)]', s.critical && 'bg-danger-soft even:bg-danger-soft')} data-testid={`row-${row.code ?? row.parameter_id}`}>
            <td className="px-3 py-1.5 text-[14px] leading-snug">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span className="font-medium text-ink">{row.name}</span>
                    {row.is_calculated ? <span className="rounded bg-active px-1.5 text-[11px] font-medium text-ink-2">{t('lab.calculated')}</span> : null}
                    {analyzer ? (
                        <span className="inline-flex items-center gap-1 rounded bg-accent-soft px-1.5 text-[11px] font-medium text-accent"><Bot className="size-3" aria-hidden />{t(sourceKey[s.source as 'analyzer'])}</span>
                    ) : null}
                    {s.isDefault ? <span className="rounded bg-warning-soft px-1.5 text-[11px] font-medium text-warning">{t('lab.defaultConfirm')}</span> : null}
                    {s.status === 'draft' && !s.isDefault && !s.dirty ? <span className="text-[11px] text-ink-3">{t('lab.status.draft')}</span> : null}
                </div>
                <div className="text-[12px] text-ink-3 md:hidden">{[ref, row.unit].filter(Boolean).join(' ')}</div>
            </td>
            <td className="px-2 py-1">
                {editable ? (
                    <input
                        data-grid="" data-key={key} value={s.value} autoComplete="off" spellCheck={false} placeholder={placeholder} aria-label={`${row.name}${row.unit ? ` (${row.unit})` : ''}`}
                        onChange={(e) => store.setValue(key, e.target.value)}
                        onBlur={() => store.resolveOption(key)}
                        onFocus={(e) => e.currentTarget.select()}
                        className={cn(controlClass, 'h-9 text-[15px] tabular-nums', abnormal && 'font-semibold', s.critical && 'shadow-[0_0_0_2px_var(--danger)]', s.isDefault && 'text-ink-3 italic')}
                    />
                ) : (
                    <div className="flex items-center gap-1.5 px-3 py-1.5 text-[15px] font-medium tabular-nums">
                        <span className={cn(abnormal && 'font-bold')}>{s.value || '–'}</span>
                        {canAmend && s.resultId && ['verified', 'approved', 'amended'].includes(s.status ?? '') ? (
                            <button onClick={() => onAmend(s.resultId as string, row.name, s.value, s.critical)} className="rounded p-1 text-ink-3 hover:bg-hover hover:text-ink" aria-label={t('lab.amend.open', { name: row.name })} title={t('lab.amend.title')}>
                                <Pencil className="size-3.5" aria-hidden />
                            </button>
                        ) : null}
                    </div>
                )}
            </td>
            <td className="px-2 py-1.5 text-[13px]">
                <div className="flex flex-wrap items-center gap-1.5">
                    <FlagWord flag={s.flag} borderline={s.borderline} />
                    {s.deltaFlag ? <span className="rounded bg-warning-soft px-1 text-[11px] font-semibold text-warning" title={t('lab.delta.title')}>Δ{s.deltaPercent !== null ? ` ${s.deltaPercent > 0 ? '+' : ''}${Math.round(s.deltaPercent)}%` : ''}</span> : null}
                    {s.critical && s.resultId && !s.called ? (
                        <button onClick={() => onCall(s.resultId as string, row.name)} className="inline-flex items-center gap-1 rounded-md bg-danger-solid px-1.5 py-0.5 text-[11px] font-semibold text-white" data-testid="critical-call-btn">
                            <PhoneCall className="size-3" aria-hidden />{t('lab.critical.call')}
                        </button>
                    ) : s.critical && s.called ? (
                        <span className="text-[11px] font-medium text-success">{t('lab.critical.called')}</span>
                    ) : null}
                </div>
            </td>
            <td className="px-2 py-1.5 text-[13px] text-ink-2 max-md:hidden">{row.unit ?? ''}</td>
            <td className="px-2 py-1.5 text-[13px] leading-snug text-ink-2 max-md:hidden">{ref}</td>
            <td className="px-2 py-1.5 text-[13px] text-ink-2 max-md:hidden">
                {row.previous?.value ? (
                    <Popover
                        label={t('lab.previous.title')}
                        align="end"
                        trigger={(p) => (
                            <button {...p} className="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 tabular-nums hover:bg-hover" aria-label={t('lab.previous.open', { name: row.name })}>
                                <History className="size-3 text-ink-3" aria-hidden />{row.previous?.value}
                            </button>
                        )}
                        panelClassName="w-64 p-3 text-[13px]"
                    >
                        <p className="font-semibold text-ink">{row.name}</p>
                        <p className="mt-1 text-ink-2">{t('lab.previous.value')}: <b className="tabular-nums">{row.previous.value}</b> {row.unit}</p>
                        <p className="text-ink-3">{row.previous.released_at ? formatDate(row.previous.released_at) : ''}</p>
                        <p className="mt-1"><FlagWord flag={row.previous.flag} /></p>
                        {s.deltaPercent !== null ? <p className="mt-1 text-ink-2">{t('lab.previous.delta')}: <b>{s.deltaPercent > 0 ? '+' : ''}{Math.round(s.deltaPercent * 10) / 10}%</b></p> : null}
                    </Popover>
                ) : (
                    <span className="px-1.5 text-ink-3">–</span>
                )}
            </td>
        </tr>
    );
});
