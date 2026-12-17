/** Client-side unique id (saved views, toasts). Falls back when crypto.randomUUID is unavailable (plain-http LAN installs). */
export function uid(): string {
    if (typeof crypto !== 'undefined' && 'randomUUID' in crypto) return crypto.randomUUID();
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
}
