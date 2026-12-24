import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useViewport, type Viewport } from '@/hooks/useMediaQuery';
import { readJson, writeJson } from '@/lib/storage';

/**
 * desktop (>= 1024): full (16rem) or icons (4rem), remembered; tablet: icons, and the full menu in a drawer; phone: the drawer only.
 * Ctrl/Cmd+B toggles.
 */
export type SidebarState = 'expanded' | 'collapsed';

interface SidebarApi {
    viewport: Viewport;
    state: SidebarState;
    drawer: boolean;
    setDrawer: (open: boolean) => void;
    toggle: () => void;
}

const KEY = 'lab.sidebar';
const Ctx = createContext<SidebarApi | null>(null);

export function SidebarProvider({ children }: { children: ReactNode }) {
    const viewport = useViewport();
    const [desktop, setDesktop] = useState<SidebarState>(() => (readJson<string>(KEY, 'expanded') === 'collapsed' ? 'collapsed' : 'expanded'));
    const [drawer, setDrawer] = useState(false);

    useEffect(() => {
        if (viewport === 'desktop') setDrawer(false);
    }, [viewport]);

    const state = viewport === 'tablet' ? 'collapsed' : desktop;
    const toggle = useCallback(() => {
        if (viewport !== 'desktop') {
            setDrawer((o) => !o);
            return;
        }
        const next = desktop === 'expanded' ? 'collapsed' : 'expanded';
        setDesktop(next);
        writeJson(KEY, next);
    }, [viewport, desktop]);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && e.key.toLowerCase() === 'b') {
                e.preventDefault();
                toggle();
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [toggle]);

    const api = useMemo<SidebarApi>(
        () => ({ viewport, state, drawer, setDrawer, toggle }),
        [viewport, state, drawer, toggle],
    );
    return <Ctx.Provider value={api}>{children}</Ctx.Provider>;
}

export function useSidebar(): SidebarApi {
    const ctx = useContext(Ctx);
    if (!ctx) throw new Error('useSidebar must be used inside <SidebarProvider>');
    return ctx;
}
