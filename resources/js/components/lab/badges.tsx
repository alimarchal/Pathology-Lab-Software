import { Badge, type Tone } from '@/components/ui';
import { HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { Flag } from '@/lib/lab/types';

/** Abnormal flags are a bold WORD plus colour (never colour alone). */
export function FlagWord({ flag, borderline, className }: { flag: Flag | undefined; borderline?: boolean; className?: string }) {
    const { t } = useI18n();
    if (!flag || flag === 'normal') {
        return borderline ? <span className={cn('font-semibold text-warning', className)}>{t('lab.flag.borderline')}</span> : null;
    }
    const map: Record<string, { key: MessageKey; cls: string }> = {
        low: { key: 'lab.flag.low', cls: 'text-accent' },
        high: { key: 'lab.flag.high', cls: 'text-danger' },
        critical_low: { key: 'lab.flag.criticalLow', cls: 'text-danger bg-danger-soft rounded px-1.5' },
        critical_high: { key: 'lab.flag.criticalHigh', cls: 'text-danger bg-danger-soft rounded px-1.5' },
        abnormal: { key: 'lab.flag.abnormal', cls: 'text-warning' },
    };
    const m = map[flag];
    if (!m) return null;
    return <span className={cn('font-bold', m.cls, className)}>{t(m.key)}</span>;
}

const PRIORITY: Record<string, { tone: Tone; key: MessageKey }> = {
    routine: { tone: 'neutral', key: 'lab.priority.routine' },
    urgent: { tone: 'warning', key: 'lab.priority.urgent' },
    stat: { tone: 'danger', key: 'lab.priority.stat' },
};

export function PriorityBadge({ priority }: { priority: string }) {
    const { t } = useI18n();
    const p = PRIORITY[priority] ?? { tone: 'neutral' as Tone, key: 'lab.priority.routine' as MessageKey };
    return <Badge tone={p.tone}>{t(p.key)}</Badge>;
}

const STATUS_TONE: Record<string, Tone> = {
    pending: 'neutral', sample_collected: 'accent', in_progress: 'accent', resulted: 'warning', verified: 'accent', approved: 'success', cancelled: 'danger',
    collected: 'accent', received: 'success', rejected: 'danger', draft: 'neutral', entered: 'warning', amended: 'warning',
    final: 'success', superseded: 'neutral', open: 'warning', accepted: 'success',
};

export function StatusBadge({ status }: { status: string }) {
    const { t } = useI18n();
    const key = `lab.status.${status}` as MessageKey;
    const label = t(key);
    return <Badge tone={STATUS_TONE[status] ?? 'neutral'}>{label === key ? status.replace(/_/g, ' ') : label}</Badge>;
}

/** TAT: overdue (red, bold word), due within the hour (amber) or on time (muted). */
export function TatBadge({ due, overdue, done }: { due: string | null; overdue?: boolean | number | string; done?: boolean }) {
    const { t } = useI18n();
    if (!due || done) return <span className="text-ink-3">–</span>;
    const ms = new Date(due).getTime() - Date.now();
    const late = Boolean(Number(overdue)) || ms < 0;
    const mins = Math.round(Math.abs(ms) / 60000);
    // isolated left-to-right: inside an Urdu sentence "18 h" would turn into "h 18"
    const span = `\u2066${mins >= 120 ? `${Math.round(mins / 60)} h` : `${mins} min`}\u2069`;
    if (late) return <Badge tone="danger" dot>{t('lab.tat.overdue', { span })}</Badge>;
    return <Badge tone={ms < 3600000 ? 'warning' : 'neutral'}>{t('lab.tat.due', { span })}</Badge>;
}

/** Friendly text for a backend business rule (`reason`), falling back to the server message. */
export function useLabError(): (e: unknown) => string {
    const { t } = useI18n();
    return (e) => {
        if (e instanceof HttpError) {
            if (e.reason) {
                const key = `lab.err.${e.reason}` as MessageKey;
                const v = t(key);
                if (v !== key) return v;
            }
            return e.message;
        }
        return e instanceof Error ? e.message : t('common.error');
    };
}
