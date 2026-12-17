/**
 * Realtime adapter boundary. The bell works with polling alone; when the server says `realtime: true` AND the host page has
 * created a Laravel Echo instance on `window.Echo` (Reverb), notifications are also pushed instantly. Echo itself is NOT bundled:
 * the app that enables Reverb installs `laravel-echo` + `pusher-js` and sets `window.Echo = new Echo({...})` before the page loads.
 */
export interface RealtimeAdapter {
    /** Subscribe to the private per-user channel. Returns an unsubscribe function. */
    subscribe(channel: string, event: string, handler: (payload: unknown) => void): () => void;
}

interface EchoLike {
    private(channel: string): { listen(event: string, cb: (payload: unknown) => void): unknown };
    leave(channel: string): void;
}

declare global {
    interface Window {
        Echo?: EchoLike;
    }
}

export function createEchoAdapter(): RealtimeAdapter | null {
    const echo = typeof window === 'undefined' ? undefined : window.Echo;
    if (!echo) return null;
    return {
        subscribe(channel, event, handler) {
            echo.private(channel).listen(event, handler);
            return () => echo.leave(`private-${channel}`);
        },
    };
}

/** Private channel name for the signed-in user (matches routes/channels.php: company.{companyId}.user.{userId}). */
export const notificationChannel = (companyId: string, userId: string): string => `company.${companyId}.user.${userId}`;
