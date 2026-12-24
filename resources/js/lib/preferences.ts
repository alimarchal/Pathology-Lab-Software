import { useEffect } from 'react';
import { usePage } from '@inertiajs/react';
import { api } from '@/lib/http';
import { getLocale, setLocale } from '@/lib/i18n';
import { readJson, writeJson, removeKey } from '@/lib/storage';
import type { SharedProps } from '@/types/shared';

/**
 * Personal settings follow the person across devices (server table `user_preferences`), while localStorage stays the fast, offline-first cache:
 * every change is written locally at once and queued for the server (kept in `lab.prefs.pending` until the network and the session allow it).
 * On the first screen after signing in, the server copy is applied to this browser.
 */
export interface ServerPreferences {
    locale: 'en' | 'ur' | null;
    theme: 'light' | 'dark' | null;
    sidebar: Record<string, boolean>;
    saved_views: SavedView[];
}

export interface SavedView {
    id: string;
    name: string;
    path: string;
    query: string;
}

const PENDING = 'lab.prefs.pending';
const SYNCED = 'lab.prefs.synced';
let timer: number | undefined;

function pending(): Record<string, unknown> {
    return readJson<Record<string, unknown>>(PENDING, {});
}

/** Queue a personal change for the server. Safe offline and safe when nobody is signed in (the push is simply dropped on 401/404). */
export function pushPreference(patch: Record<string, unknown>): void {
    writeJson(PENDING, { ...pending(), ...patch });
    window.clearTimeout(timer);
    timer = window.setTimeout(() => void flushPreferences(), 700);
}

export async function flushPreferences(): Promise<void> {
    const body = pending();
    if (Object.keys(body).length === 0 || (typeof navigator !== 'undefined' && !navigator.onLine)) return;
    try {
        await api.put('/account/preferences', body);
        removeKey(PENDING);
    } catch (e) {
        const status = (e as { status?: number }).status;
        if (status === 404 || status === 422) removeKey(PENDING); // not a staff login / a value the server refuses: do not retry forever
    }
}

export function sidebarKey(userId: string | number | undefined): string {
    return `lab.nav.groups.${userId ?? 'anon'}`;
}

/** Apply the server copy to this browser (no-op for keys the server has never stored). */
function apply(p: ServerPreferences, userId: string | number | undefined): void {
    if (p.locale && p.locale !== getLocale()) setLocale(p.locale);
    if (p.theme) {
        document.documentElement.classList.toggle('dark', p.theme === 'dark');
        try { localStorage.setItem('theme', p.theme); } catch { /* storage unavailable */ }
        window.dispatchEvent(new Event('lab:theme'));
    }
    if (Object.keys(p.sidebar).length > 0) {
        writeJson(sidebarKey(userId), p.sidebar);
        window.dispatchEvent(new Event('lab:nav')); // the menu on screen follows at once
    }
    writeJson('lab.savedViews', p.saved_views);
    window.dispatchEvent(new Event('lab:views'));
}

/** Mount once in the app shell: pull the server copy on the first screen of a sign-in, push whatever was queued while offline. */
export function usePreferenceSync(): void {
    const auth = usePage<SharedProps>().props.auth;
    // nothing else is open to a person who must first change the temporary password
    const userId = auth?.must_change_password ? undefined : auth?.user.id;
    useEffect(() => {
        if (!userId) return;
        const online = () => void flushPreferences();
        const onLocale = (e: Event) => pushPreference({ locale: (e as CustomEvent<string>).detail });
        const onPref = (e: Event) => pushPreference((e as CustomEvent<Record<string, unknown>>).detail);
        window.addEventListener('online', online);
        window.addEventListener('lab:locale', onLocale);   // only signed-in staff screens listen: public pages never call the server
        window.addEventListener('lab:pref', onPref);
        void (async () => {
            await flushPreferences();
            let done = false;
            try { done = sessionStorage.getItem(`${SYNCED}.${userId}`) === '1'; } catch { /* private mode */ }
            if (done) return;
            try {
                const r = await api.get<{ data: ServerPreferences }>('/account/preferences');
                apply(r.data, userId);
                try { sessionStorage.setItem(`${SYNCED}.${userId}`, '1'); } catch { /* private mode */ }
            } catch { /* offline or portal login: keep the local copy */ }
        })();
        return () => {
            window.removeEventListener('online', online);
            window.removeEventListener('lab:locale', onLocale);
            window.removeEventListener('lab:pref', onPref);
        };
    }, [userId]);
}

// ---- saved views (named filter sets: page path + query string) ----

export function readViews(): SavedView[] {
    return readJson<SavedView[]>('lab.savedViews', []);
}

export function saveView(name: string, path: string, query: string): SavedView[] {
    const id = `v${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
    const next = [...readViews(), { id, name: name.trim().slice(0, 60), path, query: query.replace(/^\?/, '') }].slice(-30);
    writeJson('lab.savedViews', next);
    pushPreference({ saved_views: next });
    window.dispatchEvent(new Event('lab:views'));
    return next;
}

export function deleteView(id: string): SavedView[] {
    const next = readViews().filter((v) => v.id !== id);
    writeJson('lab.savedViews', next);
    pushPreference({ saved_views: next });
    window.dispatchEvent(new Event('lab:views'));
    return next;
}
