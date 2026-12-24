import { useCallback, useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import SettingsLayout from '@/layouts/SettingsLayout';
import { Button, controlClass, Input, Select, SettingRow, SettingsGroup, Switch, useToast, SelectBox } from '@/components/ui';
import { Choice, RowInput, SaveBar } from '@/components/settings/form';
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
            toast.success(t('st.saved'));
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

    const dirty = next !== '' || JSON.stringify(rule) !== JSON.stringify(props.settings);
    const preset = PRESETS.find((p) => p.rule.format === rule.format && p.rule.reset === rule.reset)?.key ?? '';

    return (
        <SettingsLayout
            title={t('sno.title')}
            subtitle={t('sno.subtitle')}
            actions={props.branches.length > 1 ? (
                <div className="w-full sm:w-64 [&_label]:sr-only">
                    <Select
                        label={t('sno.scope')} value={props.scope ?? ''} data-testid="sno-scope"
                        onChange={(e) => router.visit(`/settings/sample-numbering${e.target.value ? `?branch=${e.target.value}` : ''}`)}
                        options={[{ value: '', label: t('sno.scopeCompany') }, ...props.branches.map((b) => ({ value: b.id, label: `${b.name}${b.override ? ` (${t('sno.override')})` : ''}` }))]}
                    />
                </div>
            ) : undefined}
        >
            <div data-testid="sample-numbering">
                {props.scope ? (
                    <p className="mb-4 flex flex-wrap items-center gap-3 text-[13px] text-ink-2">
                        {props.has_override ? <Button size="sm" onClick={() => void removeOverride()} data-testid="sno-remove-override">{t('sno.removeOverride')}</Button> : t('sno.followsCompany')}
                    </p>
                ) : null}
                <div className="grid items-start gap-6 2xl:grid-cols-2">
                    <div className="flex flex-col gap-6">
                        <SettingsGroup id="mode" title={t('sno.mode')} footer={t('sno.existingNote')}>
                            <div role="radiogroup" aria-label={t('sno.mode')} className="divide-y divide-line">
                                {modes.map((m) => (
                                    <label key={m} className="flex cursor-pointer items-start gap-3 px-4 py-3 hover:bg-hover sm:px-5">
                                        <input type="radio" name="sno-mode" checked={rule.mode === m} onChange={() => set({ mode: m })} className="mt-1 accent-[var(--accent)]" data-testid={`sno-mode-${m}`} />
                                        <span><span className="block text-[14px] font-medium text-ink">{t(`sno.mode.${m}` as MessageKey)}</span><span className="block text-[12.5px] text-ink-3">{t(`sno.mode.${m}.hint` as MessageKey)}</span></span>
                                    </label>
                                ))}
                            </div>
                        </SettingsGroup>
                        <SettingsGroup>
                            <SettingRow id="type_prefix" inline label={t('sno.typePrefix')} help={t('sno.typePrefixHint')}><Switch checked={rule.use_type_prefix} onChange={(v) => set({ use_type_prefix: v })} label={t('sno.typePrefix')} data-testid="sno-type-prefix" /></SettingRow>
                            {rule.use_type_prefix ? (
                                <div className="grid gap-3 px-4 py-4 sm:grid-cols-2 sm:px-5">
                                    {props.sample_types.map((s) => (
                                        <Input key={s.id} label={`${s.name} (${s.code})`} maxLength={3} dir="ltr" value={rule.type_prefixes[s.id] ?? ''} onChange={(e) => set({ type_prefixes: { ...rule.type_prefixes, [s.id]: e.target.value.toUpperCase().replace(/[^A-Z0-9]/g, '') } })} data-testid={`sno-prefix-${s.code}`} />
                                    ))}
                                </div>
                            ) : null}
                        </SettingsGroup>
                    </div>

                    <SettingsGroup title={t('sno.format')} description={rule.mode === 'manual' ? t('sno.manualNote') : undefined}>
                        <div className="px-4 py-4 sm:px-5" data-testid="sno-preview" aria-live="polite">
                            <p className="text-[13px] text-ink-3">{t('sno.preview')}</p>
                            {problem ? <p role="alert" className="mt-2 text-[14px] text-danger" data-testid="sno-error">{problem}</p> : (
                                <div className="mt-2 flex flex-wrap items-center gap-2">
                                    {preview.next.map((n) => <span key={n} className="ltr-iso rounded-lg bg-surface-2 px-3 py-1.5 font-mono text-[15px] font-semibold text-ink" data-testid="sno-next-number">{n}</span>)}
                                    <span className="text-[12px] text-ink-3">{t('sno.length', { n: preview.check.max_length, max: props.limits.max_length })}</span>
                                </div>
                            )}
                            {preview.check.warnings.map((w) => <p key={w} className="mt-2 rounded-lg bg-warning-soft px-3 py-2 text-[13px] text-ink-2" data-testid="sno-warning">{t('sno.analyzerWarning', { n: preview.check.max_length, limit: props.limits.analyzer_limit })}</p>)}
                        </div>
                        <SettingRow stacked label={t('sno.presets')}>
                            <SelectBox aria-label={t('sno.presets')} value={preset} onChange={(e) => { const p = PRESETS.find((x) => x.key === e.target.value); if (p) set(p.rule); }} className={controlClass} data-testid="sno-preset">
                                {preset === '' ? <option value="">{t('sno.preset.own')}</option> : null}
                                {PRESETS.map((p) => <option key={p.key} value={p.key}>{t(`sno.preset.${p.key}` as MessageKey)}</option>)}
                            </SelectBox>
                        </SettingRow>
                        <SettingRow id="format" stacked label={<label htmlFor="sno-format">{t('sno.formatLabel')}</label>} help={t('sno.formatHint')}>
                            <input
                                id="sno-format" ref={fmt} value={rule.format} onChange={(e) => set({ format: e.target.value.toUpperCase() })} spellCheck={false} autoComplete="off" dir="ltr" data-testid="sno-format"
                                aria-invalid={problem ? true : undefined} className={`${controlClass} ltr-iso font-mono`}
                            />
                            <div className="mt-2 flex flex-wrap gap-1.5">
                                {TOKENS.map((tok) => <button key={tok} type="button" onClick={() => addToken(tok)} className="ltr-iso rounded-md bg-active px-2 py-1 font-mono text-[12px] text-ink-2 hover:text-ink">{tok}</button>)}
                            </div>
                        </SettingRow>
                        <SettingRow id="reset" stacked label={t('sno.reset')}>
                            <Choice<Reset> label={t('sno.reset')} testId="sno-reset" value={rule.reset} onChange={(v) => set({ reset: v })} options={resets.map((r) => ({ value: r, label: t(`sno.reset.${r}` as MessageKey) }))} />
                        </SettingRow>
                        <SettingRow label={t('sno.start')} help={t('sno.startHint')}><RowInput label={t('sno.start')} type="number" value={String(rule.start)} onChange={(v) => set({ start: Number(v) || 1 })} data-testid="sno-start" /></SettingRow>
                        <SettingRow id="next" label={t('sno.next')} help={t('sno.nextHint')}><RowInput label={t('sno.next')} type="number" value={next} onChange={setNext} data-testid="sno-next" /></SettingRow>
                    </SettingsGroup>
                </div>
                <SaveBar disabled={Boolean(problem && problem !== error)} form={{ dirty, busy, error, save, undo: () => { setRule(props.settings); setNext(''); setError(null); } }} />
            </div>
        </SettingsLayout>
    );
}
