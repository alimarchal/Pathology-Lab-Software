import { useEffect, useRef } from 'react';
import { BranchSwitcher } from '@/components/shell/BranchSwitcher';
import { NavMain } from '@/components/shell/NavMain';
import { useSidebar } from '@/components/shell/SidebarContext';
import { UserMenu } from '@/components/shell/UserMenu';
import { Sheet } from '@/components/ui';
import { cn } from '@/lib/cn';
import { useI18n } from '@/lib/i18n';

const SCROLL_KEY = 'lab.sidebar.scroll';

/** Lab name + branch switcher / scrollable groups / account. Shared by the desktop sidebar and the phone drawer. */
function SidebarBody({ collapsed = false, onNavigate }: { collapsed?: boolean; onNavigate?: () => void }) {
    const scroller = useRef<HTMLDivElement>(null);

    // every page mounts its own layout: keep the menu where the person left it
    useEffect(() => {
        const el = scroller.current;
        if (!el) return;
        try { el.scrollTop = Number(sessionStorage.getItem(SCROLL_KEY) ?? 0); } catch { /* storage unavailable */ }
        const active = el.querySelector<HTMLElement>('[aria-current="page"]');
        if (active) {
            const a = active.getBoundingClientRect();
            const box = el.getBoundingClientRect();
            if (a.top < box.top || a.bottom > box.bottom) active.scrollIntoView({ block: 'center' });
        }
        const save = () => {
            try { sessionStorage.setItem(SCROLL_KEY, String(el.scrollTop)); } catch { /* storage unavailable */ }
        };
        el.addEventListener('scroll', save, { passive: true });
        return () => el.removeEventListener('scroll', save);
    }, [collapsed]);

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
    const sidebar = useSidebar();
    const { t } = useI18n();

    if (sidebar.viewport === 'phone') {
        return (
            <Sheet open={sidebar.openMobile} onClose={() => sidebar.setOpenMobile(false)} placement="start" title={t('shell.menu')}>
                <div className="-mx-3 h-[calc(100dvh-6.5rem)]" data-testid="sidebar"><SidebarBody onNavigate={() => sidebar.setOpenMobile(false)} /></div>
            </Sheet>
        );
    }

    const collapsed = sidebar.state === 'collapsed';
    return (
        <>
            {sidebar.floating ? <button type="button" aria-label={t('shell.sidebar.collapse')} className="no-print fixed inset-0 z-30 cursor-default" onClick={() => sidebar.setState('collapsed')} /> : null}
            <aside
                className={cn('no-print fixed inset-y-0 start-0 z-40 flex flex-col py-3 transition-[width] duration-200', collapsed ? 'w-16 px-2' : 'w-64 px-1', sidebar.floating && 'glass rounded-e-[20px] shadow-[var(--shadow-lg)]')}
                data-testid="sidebar"
                data-state={sidebar.state}
            >
                <SidebarBody collapsed={collapsed} />
            </aside>
        </>
    );
}
