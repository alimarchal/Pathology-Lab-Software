import { useSyncExternalStore } from 'react';

/** Session-expiry (HTTP 419 / 401) signal, raised by lib/http.ts and by the Inertia httpException hook. */
let expired = false;
const listeners = new Set<() => void>();

export function markSessionExpired(): void {
    if (expired) return;
    expired = true;
    listeners.forEach((l) => l());
}

export function clearSessionExpired(): void {
    expired = false;
    listeners.forEach((l) => l());
}

export function useSessionExpired(): boolean {
    return useSyncExternalStore(
        (cb) => {
            listeners.add(cb);
            return () => listeners.delete(cb);
        },
        () => expired,
        () => false,
    );
}
