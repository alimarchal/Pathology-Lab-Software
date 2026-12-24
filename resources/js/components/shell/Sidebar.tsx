import { useCallback, useLayoutEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';
import { BranchSwitcher } from '@/components/shell/BranchSwitcher';
import { NavMain } from '@/components/shell/NavMain';
import { useSidebar } from '@/components/shell/SidebarContext';
import { UserMenu } from '@/components/shell/UserMenu';
import { Sheet } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

const SCROLL_KEY = 'lab.sidebar.scroll';
/** A little longer than the width transition (200 ms). */
const MOVE_MS = 240;

/** Lab name + branch switcher / scrollable groups / account. Shared by the desktop sidebar and the drawer. */
function SidebarBody({ collapsed = false, onNavigate }: { collapsed?: boolean; onNavigate?: () => void }) {
    const scroller = useRef<HTMLDivElement>(null);
    const { url } = usePage();

    // every page mounts its own layout: before the first paint, put the menu back where the person left it, with the current entry in view
    useLayoutEffect(() => {
        const el = scroller.current;
        if (!el || collapsed) return;
        try { el.scrollTop = Number(sessionStorage.getItem(SCROLL_KEY) ?? 0); } catch { /* storage unavailable */ }
        const a = el.querySelector('[aria-current="page"]')?.getBoundingClientRect();
        const box = el.getBoundingClientRect();
        if (a && (a.top < box.top || a.bottom > box.bottom)) el.scrollTop += a.top - box.top - (box.height - a.height) / 2;
        const save = () => {
            try { sessionStorage.setItem(SCROLL_KEY, String(el.scrollTop)); } catch { /* storage unavailable */ }
        };
        el.addEventListener('scroll', save, { passive: true });
        return () => el.removeEventListener('scroll', save);
    }, [collapsed, url]);

    return (
        <div className="flex h-full min-h-0 flex-col">
            <div className={cn('shrink-0 pb-2', collapsed ? 'flex justify-center' : 'px-2')}><BranchSwitcher rail={collapsed} /></div>
            <div ref={scroller} className={cn('scrollbar-none min-h-0 flex-1 overflow-y-auto py-2', !collapsed && 'px-2')}>
                <NavMain collapsed={collapsed} onNavigate={onNavigate} />
            </div>
            <div className={cn('shrink-0 border-t border-line pt-2', collapsed ? 'flex justify-center' : 'px-2')}><UserMenu rail={collapsed} /></div>
        </div>
    );
}

export function AppSidebar() {
    const { viewport, state, drawer, setDrawer } = useSidebar();
    const { t } = useI18n();
    const collapsed = state === 'collapsed';
    const body = useRef<HTMLDivElement>(null);

    // Escape first closes a menu opened inside the drawer (branch, account), then the drawer itself
    const close = useCallback(() => {
        if (!body.current?.querySelector('[aria-haspopup][aria-expanded="true"]')) setDrawer(false);
    }, [setDrawer]);

    // while the width moves, what does not fit yet is cut off instead of lying over the page
    const [moving, setMoving] = useState(false);
    const last = useRef(collapsed);
    useLayoutEffect(() => {
        if (last.current === collapsed) return;
        last.current = collapsed;
        setMoving(true);
        const timer = window.setTimeout(() => setMoving(false), MOVE_MS);
        return () => window.clearTimeout(timer);
    }, [collapsed]);

    return (
        <>
            {viewport === 'phone' ? null : (
                <aside
                    className={cn('no-print fixed inset-y-0 start-0 z-40 py-3 transition-[width] duration-200', collapsed ? 'w-16 px-2' : 'w-64 px-1', moving && 'overflow-clip')}
                    data-testid="sidebar"
                    data-state={state}
                >
                    <div className={cn('h-full', collapsed ? 'w-12' : 'w-62')}><SidebarBody collapsed={collapsed} /></div>
                </aside>
            )}
            {viewport === 'desktop' ? null : (
                <Sheet open={drawer} onClose={close} placement="start" title={t('shell.drawer')}>
                    <div ref={body} className="-mx-3 h-full" data-testid={viewport === 'phone' ? 'sidebar' : 'sidebar-drawer'}><SidebarBody onNavigate={() => setDrawer(false)} /></div>
                </Sheet>
            )}
        </>
    );
}
