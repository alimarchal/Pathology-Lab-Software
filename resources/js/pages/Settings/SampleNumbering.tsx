import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import AppLayout from '@/layouts/AppLayout';
import { Badge, Button, Card, Input, Segmented, Select, Switch, useToast } from '@/components/ui';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

type Mode = 'auto' | 'manual' | 'auto_or_scan';
type Reset = 'never' | 'yearly' | 'monthly' | 'daily';
interface Rule { mode: Mode; format: string; reset: Reset; start: number; use_type_prefix: boolean; type_prefixes: Record<string, string> }
interface Check { errors: Record<string, string>; warnings: string[]; max_length: number }
interface Props {
    scope: string | null; settings: Rule; has_override: boolean;
    branches: Array<{ id: string; name: string; code: string; override: boolean }>;
    sample_types: Array<{ id: string; code: string; name: string }>;
    preview: { next: string[]; check: Check };
    limits: { max_length: number; analyzer_limit: number };
}

const TOKENS = ['{BRANCH}', '{YY}', '{YYYY}', '{MM}', '{DD}', '{SEQ:4}', '{SEQ:6}'];
const PRESETS: Array<{ key: string; rule: Pick<Rule, 'format' | 'reset'> }> = [
    { key: 'stock', rule: { format: 'S{BRANCH}{YY}{SEQ:7}', reset: 'yearly' } },
    { key: 'daily', rule: { format: '{YY}{MM}{DD}-{SEQ:4}', reset: 'daily' } },
    { key: 'yearly', rule: { format: '{BRANCH}-{YY}-{SEQ:6}', reset: 'yearly' } },
    { key: 'monthly', rule: { format: '{YY}{MM}-{SEQ:5}', reset: 'monthly' } },
    { key: 'running', rule: { format: 'L{SEQ:8}', reset: 'never' } },
];

/** Settings > Sample numbering: mode (auto / scan / both), number format with live preview, reset period, optional tube-type prefixes, per-branch override. */
export default function SampleNumbering(props: Props) {
    const { t } = useI18n();
    const toast = useToast();
    const [rule, setRule] = useState<Rule>(props.settings);
    const [next, setNext] = useState('');
    const [preview, setPreview] = useState(props.preview);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const fmt = useRef<HTMLInputElement>(null);
    const body = useCallback(() => ({ branch_id: props.scope, ...rule, next_number: next === '' ? undefined : Number(next) }), [props.scope, rule, next]);

    useEffect(() => { setRule(props.settings); setPreview(props.preview); setNext(''); }, [props.settings, props.preview, props.scope]);

    useEffect(() => {
        const h = window.setTimeout(() => {
            api.post<{ data: { check: Check; next: string[] } }>('/settings/sample-numbering/preview', { branch_id: props.scope, ...rule }).then((r) => setPreview({ next: r.data.next, check: r.data.check })).catch(() => undefined);
        }, 250);
        return () => window.clearTimeout(h);
    }, [rule, props.scope]);

    const set = (p: Partial<Rule>) => { setError(null); setRule((r) => ({ ...r, ...p })); };
    const addToken = (tok: string) => {
        const el = fmt.current;
        const at = el?.selectionStart ?? rule.format.length;
        set({ format: rule.format.slice(0, at) + tok + rule.format.slice(el?.selectionEnd ?? at) });
        window.setTimeout(() => el?.focus(), 0);
    };

    const save = async () => {
        setBusy(true);
        setError(null);
        try {
            await api.put('/settings/sample-numbering', body());
            toast.success(t('sno.saved'));
            router.reload();
        } catch (e) {
            setError(e instanceof HttpError ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };

    const removeOverride = async () => {
        if (!props.scope) return;
        try {
            await api.delete('/settings/sample-numbering', { branch_id: props.scope });
            toast.success(t('sno.saved'));
            router.visit('/settings/sample-numbering');
        } catch (e) {
            setError(e instanceof HttpError ? e.message : t('common.error'));
        }
    };

    const problem = preview.check.errors.format ?? preview.check.errors.type_prefixes ?? error;
    const modes: Mode[] = ['auto', 'auto_or_scan', 'manual'];
    const resets: Reset[] = ['never', 'yearly', 'monthly', 'daily'];

    return (
        <AppLayout title={t('sno.title')}>
            <div className="mx-auto max-w-[860px]" data-testid="sample-numbering">
                <h1 className="text-[26px] leading-8 font-semibold tracking-tight text-ink">{t('sno.title')}</h1>
                <p className="mt-1 text-[14px] text-ink-3">{t('sno.subtitle')}</p>

                <Card className="mt-5 p-5">
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="min-w-[220px] flex-1">
                            <Select
                                label={t('sno.scope')} value={props.scope ?? ''} data-testid="sno-scope"
                                onChange={(e) => router.visit(`/settings/sample-numbering${e.target.value ? `?branch=${e.target.value}` : ''}`)}
                                options={[{ value: '', label: t('sno.scopeCompany') }, ...props.branches.map((b) => ({ value: b.id, label: `${b.name} (${b.code})${b.override ? ` - ${t('sno.override')}` : ''}` }))]}
                            />
                        </div>
                        {props.scope && props.has_override ? <Button variant="ghost" onClick={() => void removeOverride()} data-testid="sno-remove-override">{t('sno.removeOverride')}</Button> : null}
                    </div>
                    {props.scope && !props.has_override ? <p className="mt-2 text-[13px] text-ink-3">{t('sno.followsCompany')}</p> : null}
                </Card>

                <Card className="mt-4 p-5">
                    <h2 className="text-[16px] font-semibold text-ink">{t('sno.mode')}</h2>
                    <div className="mt-3 grid gap-3 md:grid-cols-3" role="radiogroup" aria-label={t('sno.mode')}>
                        {modes.map((m) => (
                            <button
                                key={m} type="button" role="radio" aria-checked={rule.mode === m} data-testid={`sno-mode-${m}`} onClick={() => set({ mode: m })}
                                className={`rounded-xl p-4 text-start transition ${rule.mode === m ? 'bg-accent-soft shadow-[0_0_0_2px_var(--accent)]' : 'bg-surface-2 shadow-[0_0_0_1px_var(--border-strong)]'}`}
                            >
                                <p className="text-[15px] font-semibold text-ink">{t(`sno.mode.${m}` as MessageKey)}</p>
                                <p className="mt-1 text-[13px] text-ink-3">{t(`sno.mode.${m}.hint` as MessageKey)}</p>
                            </button>
                        ))}
                    </div>
                </Card>

                <Card className={`mt-4 p-5 ${rule.mode === 'manual' ? 'opacity-60' : ''}`}>
                    <h2 className="text-[16px] font-semibold text-ink">{t('sno.format')}</h2>
                    {rule.mode === 'manual' ? <p className="mt-1 text-[13px] text-ink-3">{t('sno.manualNote')}</p> : null}
                    <div className="mt-3 flex flex-wrap gap-2" aria-label={t('sno.presets')}>
                        {PRESETS.map((p) => (
                            <Button key={p.key} size="sm" variant={rule.format === p.rule.format && rule.reset === p.rule.reset ? 'primary' : 'secondary'} onClick={() => set(p.rule)} data-testid={`sno-preset-${p.key}`}>
                                {t(`sno.preset.${p.key}` as MessageKey)}
                            </Button>
                        ))}
                    </div>
                    <div className="mt-4 grid gap-4 md:grid-cols-2">
                        <div>
                            <label htmlFor="sno-format" className="mb-1.5 block text-[13px] font-medium text-ink-2">{t('sno.formatLabel')}</label>
                            <input
                                id="sno-format" ref={fmt} value={rule.format} onChange={(e) => set({ format: e.target.value.toUpperCase() })} spellCheck={false} autoComplete="off" dir="ltr" data-testid="sno-format"
                                aria-invalid={problem ? true : undefined}
                                className="ltr-iso h-10 w-full rounded-[10px] bg-surface px-3 font-mono text-sm text-ink shadow-[0_0_0_1px_var(--border-strong)] focus:shadow-[0_0_0_1px_var(--accent),var(--ring)] aria-[invalid=true]:shadow-[0_0_0_1px_var(--danger)]"
                            />
                            <div className="mt-2 flex flex-wrap gap-1.5">
                                {TOKENS.map((tok) => <button key={tok} type="button" onClick={() => addToken(tok)} className="ltr-iso rounded-md bg-active px-2 py-1 font-mono text-[12px] text-ink-2 hover:bg-surface-2">{tok}</button>)}
                            </div>
                            <p className="mt-2 text-[12px] text-ink-3">{t('sno.formatHint')}</p>
                        </div>
                        <div className="flex flex-col gap-4">
                            <div>
                                <p className="mb-1.5 text-[13px] font-medium text-ink-2">{t('sno.reset')}</p>
                                <Segmented<Reset> label={t('sno.reset')} value={rule.reset} onChange={(v) => set({ reset: v })} options={resets.map((r) => ({ value: r, label: t(`sno.reset.${r}` as MessageKey) }))} />
                            </div>
                            <div className="grid grid-cols-2 gap-3">
                                <Input label={t('sno.start')} type="number" min={1} value={String(rule.start)} onChange={(e) => set({ start: Number(e.target.value) || 1 })} hint={t('sno.startHint')} data-testid="sno-start" />
                                <Input label={t('sno.next')} type="number" min={1} value={next} onChange={(e) => setNext(e.target.value)} hint={t('sno.nextHint')} data-testid="sno-next" />
                            </div>
                        </div>
                    </div>

                    <div className="mt-5 rounded-xl bg-surface-2 p-4" data-testid="sno-preview" aria-live="polite">
                        <p className="text-[13px] font-medium text-ink-2">{t('sno.preview')}</p>
                        {problem ? <p role="alert" className="mt-2 text-[14px] text-danger" data-testid="sno-error">{problem}</p> : (
                            <div className="mt-2 flex flex-wrap items-center gap-2">
                                {preview.next.map((n) => <span key={n} className="ltr-iso rounded-lg bg-surface px-3 py-1.5 font-mono text-[15px] font-semibold text-ink shadow-[0_0_0_1px_var(--border)]" data-testid="sno-next-number">{n}</span>)}
                                <Badge tone="neutral">{t('sno.length', { n: preview.check.max_length, max: props.limits.max_length })}</Badge>
                            </div>
                        )}
                        {preview.check.warnings.map((w) => <p key={w} className="mt-2 rounded-lg bg-warning-soft px-3 py-2 text-[13px] text-ink-2" data-testid="sno-warning">{t('sno.analyzerWarning', { n: preview.check.max_length, limit: props.limits.analyzer_limit })}</p>)}
                    </div>
                </Card>

                <Card className="mt-4 p-5">
                    <div className="flex items-start gap-4">
                        <div className="min-w-0 flex-1"><h2 className="text-[16px] font-semibold text-ink">{t('sno.typePrefix')}</h2><p className="mt-0.5 text-[13px] text-ink-3">{t('sno.typePrefixHint')}</p></div>
                        <Switch checked={rule.use_type_prefix} onChange={(v) => set({ use_type_prefix: v })} label={t('sno.typePrefix')} data-testid="sno-type-prefix" />
                    </div>
                    {rule.use_type_prefix ? (
                        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            {props.sample_types.map((s) => (
                                <Input key={s.id} label={`${s.name} (${s.code})`} maxLength={3} dir="ltr" value={rule.type_prefixes[s.id] ?? ''} onChange={(e) => set({ type_prefixes: { ...rule.type_prefixes, [s.id]: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '') } })} data-testid={`sno-prefix-${s.code}`} />
                            ))}
                        </div>
                    ) : null}
                </Card>

                <div className="mt-5 flex items-center justify-end gap-3">
                    <Button variant="primary" loading={busy} disabled={Boolean(problem)} onClick={() => void save()} data-testid="sno-save">{t('sno.save')}</Button>
                </div>
                <p className="mt-4 text-[13px] text-ink-3">{t('sno.existingNote')}</p>
            </div>
        </AppLayout>
    );
}
