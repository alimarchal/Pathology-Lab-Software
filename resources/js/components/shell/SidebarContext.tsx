import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useViewport, type Viewport } from '@/hooks/useMediaQuery';
import { readJson, writeJson } from '@/lib/storage';

/**
 * desktop (>= 1024): full (16rem) or icons (4rem), remembered; tablet: icons, expanding floats over the page; phone: a drawer.
 * Ctrl/Cmd+B toggles.
 */
export type SidebarState = 'expanded' | 'collapsed';

interface SidebarApi {
    viewport: Viewport;
    state: SidebarState;
    floating: boolean;
    openMobile: boolean;
    setOpenMobile: (open: boolean) => void;
    toggle: () => void;
    setState: (s: SidebarState) => void;
}

const KEY = 'lab.sidebar';
const Ctx = createContext<SidebarApi | null>(null);

export function SidebarProvider({ children }: { children: ReactNode }) {
    const viewport = useViewport();
    const [desktop, setDesktop] = useState<SidebarState>(() => (readJson<string>(KEY, 'expanded') === 'collapsed' ? 'collapsed' : 'expanded'));
    const [tablet, setTablet] = useState<SidebarState>('collapsed');
    const [openMobile, setOpenMobile] = useState(false);

    useEffect(() => {
        if (viewport !== 'phone') setOpenMobile(false);
        if (viewport !== 'tablet') setTablet('collapsed');
    }, [viewport]);

    const setState = useCallback((s: SidebarState) => {
        if (viewport === 'tablet') {
            setTablet(s);
            return;
        }
        setDesktop(s);
        writeJson(KEY, s);
    }, [viewport]);

    const state = viewport === 'tablet' ? tablet : desktop;
    const toggle = useCallback(() => {
        if (viewport === 'phone') setOpenMobile((o) => !o);
        else setState(state === 'expanded' ? 'collapsed' : 'expanded');
    }, [viewport, state, setState]);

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
        () => ({ viewport, state, floating: viewport === 'tablet' && tablet === 'expanded', openMobile, setOpenMobile, toggle, setState }),
        [viewport, state, tablet, openMobile, toggle, setState],
    );
    return <Ctx.Provider value={api}>{children}</Ctx.Provider>;
}

export function useSidebar(): SidebarApi {
    const ctx = useContext(Ctx);
    if (!ctx) throw new Error('useSidebar must be used inside <SidebarProvider>');
    return ctx;
}
