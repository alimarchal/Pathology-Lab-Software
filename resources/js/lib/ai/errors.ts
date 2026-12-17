import { HttpError } from '@/lib/http';
import type { MessageKey, t as translate } from '@/lib/i18n';

/** Business `reason` codes of docs/api/ai-contracts.md -> translated text (falls back to the server message). */
export function aiErrorText(e: unknown, t: typeof translate): string {
    if (e instanceof HttpError) {
        const key = `ai.err.${e.reason ?? ''}` as MessageKey;
        const text = t(key);
        if (e.reason && text !== key) return text;
        const first = Object.values(e.firstErrors)[0];
        return first ?? e.message;
    }
    return t('common.error');
}
