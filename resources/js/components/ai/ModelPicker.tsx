import { ChevronDown } from 'lucide-react';
import { Badge, Button, Popover } from '@/components/ui';
import type { ProviderInfo } from '@/lib/ai/types';
import { useI18n } from '@/lib/i18n';

export interface PickedModel {
    provider: string;
    model: string;
}

interface Props {
    providers: ReadonlyArray<ProviderInfo>;
    value: ReadonlyArray<PickedModel>;
    onChange: (next: PickedModel[]) => void;
    max?: number;
    disabled?: boolean;
}

/** Popover (translucent, blurred) to choose up to three models and optionally type a model name per provider. Keys are never entered here: they live in .env. */
export function ModelPicker({ providers, value, onChange, max = 3, disabled }: Props) {
    const { t } = useI18n();
    const picked = new Map(value.map((v) => [v.provider, v.model]));
    const toggle = (p: ProviderInfo, on: boolean) => {
        if (on) {
            if (picked.size >= max) return;
            onChange([...value, { provider: p.name, model: '' }]);
        } else onChange(value.filter((v) => v.provider !== p.name));
    };
    const rename = (name: string, model: string) => onChange(value.map((v) => (v.provider === name ? { ...v, model } : v)));
    return (
        <Popover
            label={t('ai.picker.title')}
            panelClassName="ai-glass w-[min(26rem,calc(100vw-2rem))] p-3"
            trigger={(tp) => (
                <Button {...tp} disabled={disabled} data-testid="ai-model-picker">
                    {t('ai.picker.button', { n: value.length })}
                    <ChevronDown className="size-4" aria-hidden />
                </Button>
            )}
        >
            <p className="mb-2 text-[12px] text-ink-3">{t('ai.picker.hint', { n: max })}</p>
            <ul className="flex flex-col gap-2">
                {providers.map((p) => {
                    const on = picked.has(p.name);
                    return (
                        <li key={p.name} className="rounded-lg p-2 ring-1 ring-line">
                            <div className="flex items-center justify-between gap-2">
                                <label className="inline-flex min-w-0 cursor-pointer items-center gap-2.5 text-[14px] font-medium text-ink">
                                    <input type="checkbox" className="size-[18px] accent-[var(--accent)]" checked={on} disabled={!on && picked.size >= max} onChange={(e) => toggle(p, e.target.checked)} />
                                    <span className="truncate">{p.label}</span>
                                </label>
                                <Badge tone={p.configured ? 'success' : 'neutral'}>{p.configured ? t('ai.picker.keyEnv') : t('ai.picker.noKey')}</Badge>
                            </div>
                            {on ? (
                                <input
                                    aria-label={t('ai.picker.model', { name: p.label })}
                                    value={picked.get(p.name) ?? ''}
                                    onChange={(e) => rename(p.name, e.target.value)}
                                    placeholder={p.default_model || t('ai.picker.modelPh')}
                                    dir="ltr"
                                    className="mt-2 h-9 w-full rounded-lg bg-surface px-3 text-[13px] text-ink shadow-[0_0_0_1px_var(--border-strong)] placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]"
                                />
                            ) : null}
                        </li>
                    );
                })}
            </ul>
        </Popover>
    );
}
