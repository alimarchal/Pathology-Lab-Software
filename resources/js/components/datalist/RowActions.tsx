import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { router } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { IconButton } from '@/components/ui/Button';
import { MenuItem } from '@/components/ui/Popover';
import { useI18n } from '@/lib/i18n';
import type { RowAction } from '@/components/datalist/types';

/**
 * "..." menu for one row. Rendered in a portal with fixed positioning so it is never clipped by the table's scroll container.
 * Flips above the trigger near the bottom edge; aligned to the end edge (RTL aware).
 */
export function RowActions({ actions, label }: { actions: ReadonlyArray<RowAction>; label?: string }) {
    const { t } = useI18n();
    const visible = actions.filter((a) => !a.hidden);
    const [open, setOpen] = useState(false);
    const [pos, setPos] = useState<{ top: number; left: number; up: boolean } | null>(null);
    const btn = useRef<HTMLButtonElement>(null);
    const menu = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        if (!open || !btn.current) return;
        const r = btn.current.getBoundingClientRect();
        const rtl = document.documentElement.dir === 'rtl';
        const w = 224;
        const up = r.bottom + 260 > window.innerHeight && r.top > 260;
        const left = rtl ? Math.max(8, r.left) : Math.min(window.innerWidth - w - 8, r.right - w);
        setPos({ top: up ? r.top - 6 : r.bottom + 6, left, up });
    }, [open]);

    useEffect(() => {
        if (!open) return;
        menu.current?.querySelector<HTMLElement>('[role=menuitem]')?.focus();
        const close = (e: Event) => {
            if (e.type === 'pointerdown' && (menu.current?.contains(e.target as Node) || btn.current?.contains(e.target as Node))) return;
            setOpen(false);
        };
        const onKey = (e: KeyboardEvent) => {
            const items = Array.from(menu.current?.querySelectorAll<HTMLElement>('[role=menuitem]:not([disabled])') ?? []);
            const i = items.indexOf(document.activeElement as HTMLElement);
            if (e.key === 'Escape') {
                e.stopPropagation();
                setOpen(false);
                btn.current?.focus();
            } else if (e.key === 'ArrowDown') {
                e.preventDefault();
                items[(i + 1) % items.length]?.focus();
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                items[(i - 1 + items.length) % items.length]?.focus();
            } else if (e.key === 'Tab') setOpen(false);
        };
        document.addEventListener('pointerdown', close);
        window.addEventListener('scroll', close, true);
        window.addEventListener('resize', close);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('pointerdown', close);
            window.removeEventListener('scroll', close, true);
            window.removeEventListener('resize', close);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    if (visible.length === 0) return null;
    return (
        <>
            <IconButton
                ref={btn}
                label={label ?? t('list.rowActions')}
                icon={<MoreHorizontal className="size-[18px]" aria-hidden />}
                className="size-8"
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={(e) => {
                    e.stopPropagation();
                    setOpen((o) => !o);
                }}
                onKeyDown={(e) => e.stopPropagation()}
                data-testid="row-actions"
            />
            {open && pos
                ? createPortal(
                      <div
                          ref={menu}
                          role="menu"
                          aria-label={label ?? t('list.rowActions')}
                          style={{ top: pos.top, left: pos.left, transform: pos.up ? 'translateY(-100%)' : undefined }}
                          className="anim-pop fixed z-[60] w-56 rounded-xl bg-surface p-1.5 text-sm shadow-[var(--shadow-md)] ring-1 ring-line"
                      >
                          {visible.map((a) => (
                              <MenuItem
                                  key={a.key}
                                  icon={a.icon}
                                  danger={a.danger}
                                  disabled={a.disabled}
                                  onClick={(e) => {
                                      e.stopPropagation();
                                      setOpen(false);
                                      if (a.href) router.visit(a.href);
                                      else a.onClick?.();
                                  }}
                              >
                                  {a.label}
                              </MenuItem>
                          ))}
                      </div>,
                      document.body,
                  )
                : null}
        </>
    );
}
