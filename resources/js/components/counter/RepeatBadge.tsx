import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { AlertTriangle, History, Info, OctagonAlert } from 'lucide-react';
import { Button, Sheet } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';
import type { PreviousResult, RepeatItem, RepeatStatus, RepeatTest } from '@/types/household';

const key = (i: { type: string; id: string }) => `${i.type}:${i.id}`;

/** Repeat-test lookup for the basket: ONE request for all lines, refreshed when the patient or the basket changes. Never blocks anything. */
export function useRepeatCheck(patientId: string | null, basket: ReadonlyArray<{ type: string; id: string }>) {
    const [map, setMap] = useState<Record<string, RepeatItem>>({});
    const ids = useMemo(() => basket.map(key).sort().join(','), [basket]);
    const last = useRef('');

    useEffect(() => {
        if (!patientId || ids === '') {
            setMap({});
            last.current = '';
            return;
        }
        const sig = `${patientId}|${ids}`;
        if (sig === last.current) return;
        const ac = new AbortController();
        const timer = window.setTimeout(() => {
            api.get<{ data: RepeatItem[] }>(`/lab/patients/${patientId}/repeat-check`, { items: ids }, ac.signal)
                .then((r) => {
                    last.current = sig;
                    setMap(Object.fromEntries(r.data.map((i) => [key(i), i])));
                })
                .catch(() => undefined); // awareness only: a failed lookup never stops an order
        }, 120);
        return () => {
            window.clearTimeout(timer);
            ac.abort();
        };
    }, [patientId, ids]);

    return map;
}

export function useAgo() {
    const { t } = useI18n();
    return (days: number | null) => (days === null ? '' : days === 0 ? t('hh.rep.today') : days === 1 ? t('hh.rep.yesterday') : t('hh.rep.daysAgo', { n: days }));
}

const STYLE: Record<Exclude<RepeatStatus, null>, { box: string; icon: typeof Info }> = {
    open_today: { box: 'bg-danger-soft text-danger', icon: OctagonAlert },
    within_window: { box: 'bg-warning-soft text-warning', icon: AlertTriangle },
    info: { box: 'bg-active text-ink-2', icon: Info },
};

function resultText(t: RepeatTest, tr: (k: MessageKey, v?: Record<string, string | number>) => string): string | null {
    if (!t.result) return null;
    const flag = t.result.flag && t.result.flag !== 'normal' ? ` · ${tr(`hh.flag.${t.result.flag}` as MessageKey)}` : '';
    const more = t.result.abnormal_count > 1 ? ` (+${t.result.abnormal_count - 1})` : '';

    return tr('hh.rep.result', { value: `${t.result.parameter} ${t.result.value}${t.result.unit ? ` ${t.result.unit}` : ''}${flag}${more}` });
}

/** One coloured line under a basket row: red = identical order open today, amber = inside the repeat window, grey = done before. */
export function RepeatBadge({ item, onView }: { item: RepeatItem | undefined; onView: (test: RepeatTest) => void }) {
    const { t } = useI18n();
    const ago = useAgo();
    if (!item || !item.status) return null;
    const style = STYLE[item.status];
    const Icon = style.icon;

    return (
        <div className={cn('mt-1.5 flex flex-col gap-1.5 rounded-lg px-2.5 py-2 text-[13px]', style.box)} data-testid="repeat-badge" data-status={item.status}>
            {item.tests.map((r) => (
                <div key={r.test_id} className="flex items-start gap-2">
                    <Icon className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <div className="min-w-0 flex-1">
                        <p className="font-medium">
                            <span className="sr-only">{t('hh.rep.warning')}: </span>
                            {item.type === 'package' ? <span className="me-1 ltr-iso">{r.code}:</span> : null}
                            {r.status === 'open_today'
                                ? t('hh.rep.open', { no: r.open_order_no ?? '' })
                                : r.status === 'within_window'
                                  ? t('hh.rep.within', { date: formatDate(r.last_done_at), ago: ago(r.days_ago), days: r.window_days ?? 0 })
                                  : t('hh.rep.info', { date: formatDate(r.last_done_at), ago: ago(r.days_ago) })}
                        </p>
                        {resultText(r, t) ? <p>{resultText(r, t)}</p> : null}
                        {r.status !== 'info' ? <p className="text-xs">{t('hh.rep.warnOnly')}</p> : null}
                        {r.result ? (
                            <button type="button" onClick={() => onView(r)} data-testid="view-previous" className="mt-1 inline-flex items-center gap-1 rounded-md px-1 py-0.5 text-[13px] font-semibold underline underline-offset-2 hover:bg-black/5 focus-visible:outline-2 focus-visible:outline-current">
                                <History className="size-3.5" aria-hidden />
                                {t('hh.rep.view')}
                            </button>
                        ) : null}
                    </div>
                </div>
            ))}
        </div>
    );
}

/** The latest released result set of one test, fetched on click (the read is audited server-side). */
export function PreviousResultSheet({ patientId, test, onClose }: { patientId: string; test: RepeatTest | null; onClose: () => void }) {
    const { t } = useI18n();
    const [data, setData] = useState<PreviousResult | null | undefined>(undefined);

    useEffect(() => {
        if (!test) return;
        setData(undefined);
        const ac = new AbortController();
        api.get<{ data: PreviousResult | null }>(`/lab/patients/${patientId}/previous-result/${test.test_id}`, undefined, ac.signal).then((r) => setData(r.data)).catch(() => setData(null));
        return () => ac.abort();
    }, [patientId, test]);

    if (!test) return null;

    return (
        <Sheet
            open
            onClose={onClose}
            title={`${t('hh.rep.sheetTitle')}: ${test.name}`}
            description={data ? t('hh.rep.sheetDesc', { test: test.code, date: formatDate(data.at), order: data.order_no }) : undefined}
            footer={
                <>
                    {data ? <Link href={`/orders/${data.order_id}`} className="inline-flex h-9 items-center rounded-[10px] bg-surface px-4 text-sm font-medium shadow-sm hover:bg-hover">{t('hh.rep.openOrder')}</Link> : null}
                    <Button onClick={onClose}>{t('common.close')}</Button>
                </>
            }
        >
            {data === undefined ? <p className="text-[14px] text-ink-3">{t('common.loading')}</p> : data === null ? <p className="text-[14px] text-ink-2">{t('hh.rep.none')}</p> : (
                <table className="w-full text-[14px]" data-testid="previous-result">
                    <thead>
                        <tr className="text-start text-xs text-ink-3">
                            <th scope="col" className="pb-2 text-start font-medium">{t('hh.rep.param')}</th>
                            <th scope="col" className="pb-2 text-start font-medium">{t('hh.rep.value')}</th>
                            <th scope="col" className="pb-2 text-start font-medium">{t('hh.rep.range')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {data.parameters.map((p) => {
                            const bad = p.flag && p.flag !== 'normal';
                            return (
                                <tr key={p.name} className="border-t border-line">
                                    <td className="py-2 pe-2 text-ink">{p.name}</td>
                                    <td className={cn('py-2 pe-2 tabular-nums', bad ? 'font-semibold text-danger' : 'text-ink')}>
                                        <span className="ltr-iso">{p.value}</span> <span className="text-xs text-ink-3">{p.unit}</span>
                                        {bad ? <span className="ms-1 text-xs">{t(`hh.flag.${p.flag}` as MessageKey)}</span> : null}
                                    </td>
                                    <td className="py-2 text-xs text-ink-3"><span className="ltr-iso">{p.range}</span></td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            )}
        </Sheet>
    );
}
