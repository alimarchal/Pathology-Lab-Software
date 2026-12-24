import { useState } from 'react';
import { SelectBox, controlClass, useToast } from '@/components/ui';
import { aiErrorText } from '@/lib/ai/errors';
import type { AiAnalysis } from '@/lib/ai/types';
import { api } from '@/lib/http';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

/** Language of the AI text on THIS report only. Starts at the lab's setting (Settings > Report extras) and leaves that setting as it is. */
export function PrintLanguage({ analysisId, value, onSaved, className }: { analysisId: string; value: string; onSaved: (a: AiAnalysis) => void; className?: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const [busy, setBusy] = useState(false);
    const save = async (language: string) => {
        setBusy(true);
        try {
            const r = await api.post<{ data: { analysis: AiAnalysis } }>(`/lab/ai/analyses/${analysisId}/print`, { print: true, language });
            toast.success(t('ai.print.langSaved'));
            onSaved(r.data.analysis);
        } catch (e) {
            toast.error(aiErrorText(e, t));
        } finally {
            setBusy(false);
        }
    };
    return (
        <SelectBox aria-label={t('ai.print.lang')} className={cn(controlClass, className)} value={value} disabled={busy} onChange={(e) => void save(e.target.value)} data-testid="ai-print-language">
            <option value="both">{t('rx.aiLang.both')}</option>
            <option value="ur">{t('rx.aiLang.ur')}</option>
            <option value="en">{t('rx.aiLang.en')}</option>
        </SelectBox>
    );
}
