import type { Bounds, Flag } from '@/lib/lab/types';

/** Mirrors App\Support\Lab\FlagCalculator (inclusive limits, critical wins) so the sheet reacts on the keystroke; the server stays authoritative. */
export function parseNumeric(raw: string): { n: number | null; qualifier: string | null } {
    const v = raw.trim();
    const q = /^(<=|>=|<|>)\s*(\d+(?:\.\d+)?)$/.exec(v);
    if (q) return { n: Number(q[2]), qualifier: q[1] ?? null };
    if (/^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$/.test(v)) return { n: Number(v), qualifier: null };
    return { n: null, qualifier: null };
}

export function clientFlag(raw: string, b: Bounds | undefined): { flag: Flag; borderline: boolean } {
    const { n, qualifier } = parseNumeric(raw);
    if (n === null || !b) return { flag: null, borderline: false };
    const { low = null, high = null, critical_low: cl = null, critical_high: ch = null } = b;
    if (low === null && high === null && cl === null && ch === null) return { flag: null, borderline: false };
    if (qualifier) {
        if (qualifier === '<' || qualifier === '<=') return { flag: cl !== null && n <= cl ? 'critical_low' : low !== null && n <= low ? 'low' : null, borderline: false };
        return { flag: ch !== null && n >= ch ? 'critical_high' : high !== null && n >= high ? 'high' : null, borderline: false };
    }
    let flag: Flag = 'normal';
    if (cl !== null && n <= cl) flag = 'critical_low';
    else if (ch !== null && n >= ch) flag = 'critical_high';
    else if (low !== null && n < low) flag = 'low';
    else if (high !== null && n > high) flag = 'high';
    let borderline = false;
    if (flag === 'normal' && low !== null && high !== null && high > low) {
        const m = (high - low) * 0.05;
        borderline = n - low <= m || high - n <= m;
    }
    return { flag, borderline };
}

export const isCritical = (f: Flag | undefined): boolean => f === 'critical_low' || f === 'critical_high';
export const isAbnormal = (f: Flag | undefined): boolean => f !== null && f !== undefined && f !== 'normal';
