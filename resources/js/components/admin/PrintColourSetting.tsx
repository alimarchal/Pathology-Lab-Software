import { useEffect, useState } from 'react';
import { Section } from '@/components/admin/kit';
import { useToast } from '@/components/ui';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';

type Mode = 'colour' | 'mono';

/** Settings > Report design > Printing: the lab default for what the Print buttons render. Hidden without settings.update. */
export function PrintColourSetting() {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const allowed = can('settings.update');
    const [mode, setMode] = useState<Mode | null>(null);
    const [busy, setBusy] = useState(false);
    const [sampleIds, setSampleIds] = useState<boolean | null>(null);

    useEffect(() => {
        if (!allowed) return;
        api.get<{ print_colour_mode?: string; print_sample_ids?: boolean }>('/settings/report-extras').then((r) => { setMode(r.print_colour_mode === 'mono' ? 'mono' : 'colour'); setSampleIds(Boolean(r.print_sample_ids)); }).catch(() => { setMode('colour'); setSampleIds(false); });
    }, [allowed]);

    if (!allowed) return null;
    const choose = async (m: Mode) => {
        if (busy || m === mode) return;
        const prev = mode;
        setMode(m); setBusy(true);
        try { await api.put('/settings/print-colour-mode', { colour_mode: m }); toast.success(t('ad.pr.saved')); } catch { setMode(prev); toast.error(t('common.error')); } finally { setBusy(false); }
    };
    const toggleSamples = async () => {
        if (busy || sampleIds === null) return;
        const next = !sampleIds;
        setSampleIds(next); setBusy(true);
        try { await api.put('/settings/print-sample-ids', { enabled: next }); toast.success(t('ad.pr.saved')); } catch { setSampleIds(!next); toast.error(t('common.error')); } finally { setBusy(false); }
    };
    const opts: Array<{ id: Mode; label: string }> = [{ id: 'colour', label: t('ad.pr.colour') }, { id: 'mono', label: t('ad.pr.mono') }];

    return (
        <Section title={t('ad.pr.title')} hint={t('ad.pr.hint')}>
            <div data-testid="print-colour">
                <span id="pr-colour-l" className="mb-1.5 block text-[13px] font-medium text-ink-2">{t('ad.pr.label')}</span>
                <div role="radiogroup" aria-labelledby="pr-colour-l" className="inline-flex gap-1 rounded-[12px] bg-active p-1">
                    {opts.map((o) => (
                        <button key={o.id} type="button" role="radio" aria-checked={mode === o.id} disabled={mode === null || busy} onClick={() => void choose(o.id)} data-testid={`print-colour-${o.id}`}
                            className={cn('h-9 min-w-32 rounded-[9px] px-4 text-sm font-medium transition disabled:opacity-60', mode === o.id ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}>
                            {o.label}
                        </button>
                    ))}
                </div>
                <p className="mt-2 text-[13px] text-ink-3">{t('ad.pr.help')}</p>
            </div>
            <div className="mt-5" data-testid="print-sample-ids">
                <label className="flex cursor-pointer items-start gap-3">
                    <input type="checkbox" className="mt-1 size-4 accent-[var(--accent)]" checked={sampleIds === true} disabled={sampleIds === null || busy} onChange={() => void toggleSamples()} data-testid="print-sample-ids-toggle" />
                    <span>
                        <span className="block text-[13px] font-medium text-ink-2">{t('ad.pr.samples')}</span>
                        <span className="mt-0.5 block text-[13px] text-ink-3">{t('ad.pr.samplesHelp')}</span>
                    </span>
                </label>
            </div>
        </Section>
    );
}
