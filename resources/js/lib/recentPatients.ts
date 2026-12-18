import { useSyncExternalStore } from 'react';

/**
 * Recently opened patients, for one-click re-selection at the counter ("recent" first, "frequent" breaks ties).
 * Only what is needed to recognise the person is kept on the device (id, name, MRN, a use counter and a time), under the signed-in user's key,
 * for 30 days at most, and it is wiped on sign-out (`clearRecentPatients`). Nothing here is a source of truth: picking one re-reads the patient.
 */
export interface RecentPatient {
    id: string;
    name: string;
    mrn: string;
    count: number;
    at: number;
}

const MAX = 8;
const TTL_MS = 30 * 24 * 3600 * 1000;
const KEY = (user: string): string => `recent-patients:${user}`;
const listeners = new Set<() => void>();
let cache: { key: string; raw: string | null; value: RecentPatient[] } | null = null;
let currentUser = 'anon';

export function setRecentUser(id: string): void {
    if (id !== currentUser) {
        currentUser = id;
        cache = null;
        listeners.forEach((l) => l());
    }
}

function read(): RecentPatient[] {
    const key = KEY(currentUser);
    let raw: string | null = null;
    try {
        raw = localStorage.getItem(key);
    } catch {
        raw = null;
    }
    if (cache && cache.key === key && cache.raw === raw) return cache.value;
    let value: RecentPatient[] = [];
    try {
        const parsed: unknown = raw ? JSON.parse(raw) : [];
        if (Array.isArray(parsed)) {
            value = parsed
                .filter((p): p is RecentPatient => typeof p === 'object' && p !== null && typeof (p as RecentPatient).id === 'string' && typeof (p as RecentPatient).name === 'string')
                .filter((p) => Date.now() - Number(p.at) < TTL_MS)
                .map((p) => ({ id: p.id, name: p.name, mrn: String(p.mrn ?? ''), count: Number(p.count) || 1, at: Number(p.at) || 0 }));
        }
    } catch {
        value = [];
    }
    cache = { key, raw, value };
    return value;
}

function write(list: RecentPatient[]): void {
    try {
        localStorage.setItem(KEY(currentUser), JSON.stringify(list));
    } catch {
        /* storage unavailable: the list simply does not persist */
    }
    cache = null;
    listeners.forEach((l) => l());
}

/** Newest first; a patient used often within the window outranks a one-off of the same age. */
export function rememberPatient(p: { id: string; name: string; mrn?: string | null }): void {
    const old = read();
    const prev = old.find((x) => x.id === p.id);
    const next: RecentPatient = { id: p.id, name: p.name, mrn: p.mrn ?? prev?.mrn ?? '', count: (prev?.count ?? 0) + 1, at: Date.now() };
    write([next, ...old.filter((x) => x.id !== p.id)].slice(0, MAX));
}

export function clearRecentPatients(): void {
    write([]);
}

export function useRecentPatients(): RecentPatient[] {
    return useSyncExternalStore(
        (cb) => {
            listeners.add(cb);
            return () => listeners.delete(cb);
        },
        read,
        () => [],
    );
}
