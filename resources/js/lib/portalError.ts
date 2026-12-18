import { t, type MessageKey } from '@/lib/i18n';

/** The portal server sends codes such as `portal.err.locked|12` so the patient reads their own language; anything else is shown as sent. */
export function portalMessage(raw: string | null | undefined): string | undefined {
    if (!raw) return undefined;
    if (!raw.startsWith('portal.err.')) return raw;
    const [code = '', n] = raw.split('|');
    return t(`pt.err.${code.slice('portal.err.'.length)}` as MessageKey, { n: n ?? '' });
}
