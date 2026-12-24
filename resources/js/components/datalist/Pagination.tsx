import { SelectBox } from '@/components/ui';
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-react';
import { useI18n } from '@/lib/i18n';
import type { PageMeta } from '@/types/shared';

const SIZES = [10, 25, 50, 100] as const;

interface Props {
    meta: PageMeta;
    onPage: (page: number) => void;
    onPerPage: (n: number) => void;
    disabled?: boolean;
}

export function Pagination({ meta, onPage, onPerPage, disabled }: Props) {
    const { t } = useI18n();
    const btn = 'grid size-8 place-items-center rounded-lg text-ink-2 transition hover:bg-hover disabled:pointer-events-none disabled:opacity-40';
    return (
        <nav aria-label={t('list.pagination')} className="no-print flex flex-wrap items-center justify-between gap-3 border-t border-line px-4 py-3 text-[13px] text-ink-3 sm:px-6">
            <p aria-live="polite" data-testid="range">
                {meta.total === 0 ? t('list.noRows') : t('list.range', { from: meta.from ?? 0, to: meta.to ?? 0, total: meta.total })}
            </p>
            <div className="flex items-center gap-2">
                <label className="flex items-center gap-2">
                    <span className="max-sm:sr-only">{t('list.perPage')}</span>
                    <SelectBox
                        value={meta.per_page}
                        onChange={(e) => onPerPage(Number(e.target.value))}
                        disabled={disabled}
                        className="h-8 rounded-lg bg-surface px-2 text-[13px] text-ink shadow-[0_0_0_1px_var(--border-strong)]"
                    >
                        {[...new Set([...SIZES, meta.per_page])].sort((a, b) => a - b).map((n) => (
                            <option key={n} value={n}>{n}</option>
                        ))}
                    </SelectBox>
                </label>
                <button className={btn} disabled={disabled || meta.current_page <= 1} onClick={() => onPage(1)} aria-label={t('list.first')}><ChevronsLeft className="size-4 rtl:rotate-180" aria-hidden /></button>
                <button className={btn} disabled={disabled || meta.current_page <= 1} onClick={() => onPage(meta.current_page - 1)} aria-label={t('list.prev')}><ChevronLeft className="size-4 rtl:rotate-180" aria-hidden /></button>
                <span className="min-w-20 text-center tabular-nums text-ink-2">{t('list.pageOf', { page: meta.current_page, pages: meta.last_page })}</span>
                <button className={btn} disabled={disabled || meta.current_page >= meta.last_page} onClick={() => onPage(meta.current_page + 1)} aria-label={t('list.next')}><ChevronRight className="size-4 rtl:rotate-180" aria-hidden /></button>
                <button className={btn} disabled={disabled || meta.current_page >= meta.last_page} onClick={() => onPage(meta.last_page)} aria-label={t('list.last')}><ChevronsRight className="size-4 rtl:rotate-180" aria-hidden /></button>
            </div>
        </nav>
    );
}
