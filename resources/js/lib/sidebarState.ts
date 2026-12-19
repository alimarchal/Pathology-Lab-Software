import { useCallback, useState } from 'react';

const KEY = 'lab.sidebar.collapsed';

function read(): boolean | null {
    try {
        const v = window.localStorage.getItem(KEY);
        return v === '1' ? true : v === '0' ? false : null;
    } catch {
        return null;
    }
}

/** Sidebar collapsed (icon rail) or open. The person's own choice is remembered in localStorage; until they choose, `fallback` applies (tablet starts collapsed). */
export function useSidebarCollapsed(fallback: boolean): { collapsed: boolean; toggle: () => void } {
    const [stored, setStored] = useState<boolean | null>(read);
    const collapsed = stored ?? fallback;
    const toggle = useCallback(() => {
        const next = !collapsed;
        setStored(next);
        try { window.localStorage.setItem(KEY, next ? '1' : '0'); } catch { /* choice just is not remembered */ }
    }, [collapsed]);
    return { collapsed, toggle };
}
