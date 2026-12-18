import { portalMessage } from '@/lib/portalError';
import { useEffect, useRef } from 'react';
import { usePage } from '@inertiajs/react';
import { useToast } from '@/components/ui';
import type { SharedProps } from '@/types/shared';

/**
 * Turns server flash messages (`flash.success` / `flash.error`) into toasts. One-time secrets (`temp_password`, `two_factor`,
 * `recovery_codes`) are deliberately NOT toasted; read them with useFlash() and show them once in a dedicated dialog.
 */
export function FlashBridge() {
    const toast = useToast();
    const flash = usePage<SharedProps>().props.flash;
    const last = useRef<{ key: string; at: number }>({ key: '', at: 0 });

    useEffect(() => {
        if (!flash) return;
        const fire = (tone: 'success' | 'error', message: string | null | undefined) => {
            if (!message) return;
            const key = `${tone}:${message}`;
            // the same payload can arrive twice (initial render + navigate): drop duplicates inside 1.5 s
            if (last.current.key === key && Date.now() - last.current.at < 1500) return;
            last.current = { key, at: Date.now() };
            toast[tone](portalMessage(message) ?? message);
        };
        fire('success', flash.success);
        fire('error', flash.error);
    }, [flash, toast]);

    return null;
}

/** Access the one-time secrets of the current response. Show them once; never store them. */
export function useFlash(): NonNullable<SharedProps['flash']> {
    return usePage<SharedProps>().props.flash ?? {};
}
