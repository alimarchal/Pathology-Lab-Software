import { useSyncExternalStore } from 'react';

/** Subscribe to a CSS media query. */
export function useMediaQuery(query: string): boolean {
    return useSyncExternalStore(
        (cb) => {
            const mq = window.matchMedia(query);
            mq.addEventListener('change', cb);
            return () => mq.removeEventListener('change', cb);
        },
        () => window.matchMedia(query).matches,
        () => false,
    );
}

export type Viewport = 'phone' | 'tablet' | 'desktop';

/** phone < 768, tablet 768-1023, desktop >= 1024 (matches the tested widths 375/768/1024/1440). */
export function useViewport(): Viewport {
    const md = useMediaQuery('(min-width: 768px)');
    const lg = useMediaQuery('(min-width: 1024px)');
    return lg ? 'desktop' : md ? 'tablet' : 'phone';
}
