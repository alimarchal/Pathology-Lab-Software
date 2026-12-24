import { Fragment, memo, useRef, useState, useSyncExternalStore, type KeyboardEvent } from 'react';
import { router } from '@inertiajs/react';
import { Bot, History, PhoneCall, Pencil, Keyboard, TriangleAlert } from 'lucide-react';
import { Button, Popover, useToast } from '@/components/ui';
import { api } from '@/lib/http';
import { useLabError } from '@/components/lab/badges';
import { NotPerformedButton } from '@/components/lab/NotPerformed';
import { controlClass } from '@/components/ui/Field';
import { FlagWord } from '@/components/lab/badges';
import { useI18n } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { rowKey, type SheetStore } from '@/lib/lab/sheetStore';
import type { SheetConflict, SheetRow, SheetSection } from '@/lib/lab/types';

interface Props {
    store: SheetStore;
    section: SheetSection;
    row: SheetRow;
    canAmend: boolean;
    orderId: string;
    onCall: (resultId: string, name: string) => void;
    onAmend: (resultId: string, name: string, value: string, critical: boolean) => void;
}

const sourceKey = { analyzer: 'lab.source.analyzer', imported: 'lab.source.imported' } as const;

/** One parameter row. Subscribes to its own key only: typing re-renders this row, never the other 100. */
export const ResultRow = memo(function ResultRow({ store, section, row, canAmend, orderId, onCall, onAmend }: Props) {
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
        <Fragment>
        <tr className={cn('group border-t border-line align-middle even:bg-[color-mix(in_srgb,var(--text-3)_5%,transparent)]', s.critical && 'bg-danger-soft even:bg-danger-soft')} data-testid={`row-${row.code ?? row.parameter_id}`}>
            <td className="py-1 ps-4 pe-2 text-[14px] leading-snug">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                    <span className="font-medium text-ink">{row.name}</span>
                    {row.is_calculated ? <span className="rounded bg-active px-1.5 text-[11px] font-medium text-ink-2">{t('lab.calculated')}</span> : null}
                    {analyzer ? (
                        <span className="inline-flex items-center gap-1 rounded bg-accent-soft px-1.5 text-[11px] font-medium text-accent" data-testid="source-badge" title={row.result?.instrument ? t('an.source.from', { name: row.result.instrument }) : undefined}><Bot className="size-3" aria-hidden />{t(sourceKey[s.source as 'analyzer'])}{row.result?.instrument ? <span className="max-w-[9ch] truncate font-normal text-ink-2">{row.result.instrument}</span> : null}</span>
                    ) : null}
                    {s.isDefault ? <span className="rounded bg-warning-soft px-1.5 text-[11px] font-medium text-warning">{t('lab.defaultConfirm')}</span> : null}
                    {s.status === 'draft' && !s.isDefault && !s.dirty ? <span className="text-[11px] text-ink-3">{t('lab.status.draft')}</span> : null}
                    {editable && section.can.enter && !analyzer && !['verified', 'approved', 'amended'].includes(s.status ?? '') ? <NotPerformedButton orderId={orderId} itemId={section.order_item_id} row={row} /> : null}
                </div>
                <div className="text-[12px] text-ink-3 md:hidden"><span className="ltr-iso">{[ref, row.unit].filter(Boolean).join(' · ')}</span> <RangeNotes row={row} /></div>
            </td>
            <td className="px-2 py-1">
                {editable ? (
                    <input
                        data-grid="" dir="auto" data-key={key} value={s.value} autoComplete="off" spellCheck={false} placeholder={placeholder} aria-label={`${row.name}${row.unit ? ` (${row.unit})` : ''}`}
                        onChange={(e) => store.setValue(key, e.target.value)}
                        onBlur={() => store.resolveOption(key)}
                        onFocus={(e) => e.currentTarget.select()}
                        className={cn(controlClass, 'h-8! pointer-coarse:h-10! text-[15px] tabular-nums rtl:text-right', abnormal && 'font-semibold', s.critical && 'shadow-[0_0_0_2px_var(--danger)]', s.isDefault && 'text-ink-3 italic')}
                    />
                ) : (
                    <div className="flex items-center gap-1.5 px-3 py-1 text-[15px] font-medium tabular-nums">
                        <span className={cn('ltr-iso', abnormal && 'font-bold')}>{s.value || '–'}</span>
                        {canAmend && s.resultId && ['verified', 'approved', 'amended'].includes(s.status ?? '') ? (
                            <button onClick={() => onAmend(s.resultId as string, row.name, s.value, s.critical)} className="rounded p-1 text-ink-3 hover:bg-hover hover:text-ink" aria-label={t('lab.amend.open', { name: row.name })} title={t('lab.amend.title')}>
                                <Pencil className="size-3.5" aria-hidden />
                            </button>
                        ) : null}
                    </div>
                )}
            </td>
            <td className="px-2 py-1 text-[13px] leading-snug text-ink-2 [overflow-wrap:anywhere] max-md:hidden"><span className="ltr-iso">{(row.unit ?? '').replace(/\//g, '/\u200B')}</span></td>
            <td className="px-2 py-1 text-[13px] leading-snug text-ink-2 max-md:hidden"><span className="ltr-iso">{ref}</span> <RangeNotes row={row} /></td>
            <td className="px-2 py-1 text-[13px]">
                <div className="flex flex-wrap items-center gap-1.5">
                    <FlagWord flag={s.flag} borderline={s.borderline} />
                    {s.deltaFlag ? <span className="rounded bg-warning-soft px-1 text-[11px] font-semibold text-warning ltr-iso" title={t('lab.delta.title')}>Δ{s.deltaPercent !== null ? ` ${s.deltaPercent > 0 ? '+' : ''}${Math.round(s.deltaPercent)}%` : ''}</span> : null}
                    {s.critical && s.resultId && !s.called ? (
                        <button onClick={() => onCall(s.resultId as string, row.name)} className="inline-flex items-center gap-1 rounded-md bg-danger-solid px-1.5 py-0.5 text-[11px] font-semibold text-white" data-testid="critical-call-btn">
                            <PhoneCall className="size-3" aria-hidden />{t('lab.critical.call')}
                        </button>
                    ) : s.critical && s.called ? (
                        <span className="text-[11px] font-medium text-success">{t('lab.critical.called')}</span>
                    ) : null}
                </div>
            </td>
            <td className="px-2 py-1 text-[13px] text-ink-2 max-md:hidden">
                {row.previous?.value ? (
                    <Popover
                        label={t('lab.previous.title')}
                        align="end"
                        trigger={(p) => (
                            <button {...p} className="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 tabular-nums hover:bg-hover" aria-label={t('lab.previous.open', { name: row.name })}>
                                <History className="size-3 shrink-0 text-ink-3" aria-hidden /><span className="ltr-iso inline-block max-w-40 truncate align-bottom">{row.previous?.value}</span>
                            </button>
                        )}
                        panelClassName="w-64 p-3 text-[13px]"
                    >
                        <p className="font-semibold text-ink">{row.name}</p>
                        <p className="mt-1 text-ink-2">{t('lab.previous.value')}: <span className="ltr-iso"><b className="tabular-nums">{row.previous.value}</b> {row.unit}</span></p>
                        <p className="text-ink-3">{row.previous.released_at ? formatDate(row.previous.released_at) : ''}</p>
                        <p className="mt-1"><FlagWord flag={row.previous.flag} /></p>
                        {s.deltaPercent !== null ? <p className="mt-1 text-ink-2">{t('lab.previous.delta')}: <b>{s.deltaPercent > 0 ? '+' : ''}{Math.round(s.deltaPercent * 10) / 10}%</b></p> : null}
                    </Popover>
                ) : (
                    <span className="px-1.5 text-ink-3">–</span>
                )}
            </td>
        </tr>
        {row.conflict ? <ConflictRow conflict={row.conflict} name={row.name} unit={row.unit ?? ''} /> : null}
        </Fragment>
    );
});

/** Marks on the reference range: no numeric range for this patient (word), range not clinically reviewed (sign; the line above the sheet explains it). */
function RangeNotes({ row }: { row: SheetRow }) {
    const { t } = useI18n();
    return (
        <>
            {row.reference?.needed ? <span className="rounded bg-warning-soft px-1.5 text-[11px] font-medium whitespace-nowrap text-warning" title={t('rng.neededHint')} data-testid="range-needed">{t('rng.needed')}</span> : null}
            {row.reference?.unreviewed ? <span role="img" aria-label={t('cso.sheet.marker')} title={t('cso.sheet.marker')} className="inline-block align-[-2px] text-warning" data-testid="range-unreviewed"><TriangleAlert className="size-3.5" aria-hidden /></span> : null}
        </>
    );
}

/** Typed value and analyzer value side by side with source badges; one keystroke (M / A) or click chooses, the choice is audited. */
function ConflictRow({ conflict, name, unit }: { conflict: SheetConflict; name: string; unit: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const err = useLabError();
    const [busy, setBusy] = useState<'manual' | 'machine' | null>(null);
    const box = useRef<HTMLTableCellElement>(null);

    const choose = async (choice: 'manual' | 'machine') => {
        if (!conflict.can_resolve || busy) return;
        setBusy(choice);
        try {
            await api.post(`/lab/results/conflicts/${conflict.id}/resolve`, { choice });
            toast.success(t(choice === 'manual' ? 'an.conflict.keptManual' : 'an.conflict.usedMachine'));
            router.reload({ only: ['sheet'] });
        } catch (e) {
            toast.error(err(e));
        } finally {
            setBusy(null);
        }
    };
    const onKey = (e: KeyboardEvent) => {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        const k = e.key.toLowerCase();
        if (k === 'm') { e.preventDefault(); void choose('manual'); }
        if (k === 'a') { e.preventDefault(); void choose('machine'); }
    };

    return (
        <tr className="border-t border-warning bg-warning-soft" data-testid="conflict-row">
            <td colSpan={6} ref={box} className="px-3 py-2" onKeyDown={onKey}>
                <div role="group" aria-label={`${t('an.conflict.title')}: ${name}`} className="flex flex-wrap items-center gap-x-5 gap-y-2">
                    <p className="flex items-center gap-1.5 text-[13px] font-semibold text-ink"><TriangleAlert className="size-4 text-warning" aria-hidden />{t('an.conflict.title')}</p>
                    <div className="flex items-center gap-2 rounded-lg bg-surface px-3 py-1.5" data-testid="conflict-manual">
                        <span className="rounded bg-active px-1.5 text-[11px] font-semibold text-ink-2">{t('an.conflict.manual')}</span>
                        <b className="ltr-iso tabular-nums text-[15px]">{conflict.manual_value ?? '–'}</b><span className="ltr-iso text-[12px] text-ink-3">{unit}</span>
                    </div>
                    <div className="flex items-center gap-2 rounded-lg bg-surface px-3 py-1.5" data-testid="conflict-machine">
                        <span className="inline-flex items-center gap-1 rounded bg-accent-soft px-1.5 text-[11px] font-semibold text-accent"><Bot className="size-3" aria-hidden />{t('an.conflict.machine')}</span>
                        <b className="ltr-iso tabular-nums text-[15px]">{conflict.machine_value}</b><span className="ltr-iso text-[12px] text-ink-3">{conflict.machine_unit ?? unit}</span>
                        <span className="text-[12px] text-ink-3">{[conflict.instrument, conflict.run_id ? t('an.conflict.run', { run: conflict.run_id }) : null].filter(Boolean).join(' · ')}</span>
                    </div>
                    {conflict.can_resolve ? (
                        <div className="ms-auto flex flex-wrap items-center gap-2">
                            <Button size="sm" loading={busy === 'manual'} onClick={() => void choose('manual')} aria-keyshortcuts="M" data-testid="keep-manual">{t('an.conflict.keepManual')} <kbd className="ms-1 rounded border border-line px-1 text-[11px]">M</kbd></Button>
                            <Button size="sm" variant="primary" loading={busy === 'machine'} onClick={() => void choose('machine')} aria-keyshortcuts="A" data-testid="use-machine">{t('an.conflict.useMachine')} <kbd className="ms-1 rounded border border-white/40 px-1 text-[11px]">A</kbd></Button>
                        </div>
                    ) : null}
                </div>
                <p className="mt-1 flex items-center gap-1.5 text-[12px] text-ink-2"><Keyboard className="size-3.5" aria-hidden />{t('an.conflict.hint')}</p>
            </td>
        </tr>
    );
}
