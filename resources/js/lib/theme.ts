import { useCallback, useEffect, useState } from 'react';

export type Theme = 'light' | 'dark';

const read = (): Theme => (document.documentElement.classList.contains('dark') ? 'dark' : 'light');

export function useTheme(): { theme: Theme; toggle: () => void } {
    const [theme, setTheme] = useState<Theme>(read);

    useEffect(() => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
        try {
            localStorage.setItem('theme', theme);
        } catch {
            /* storage unavailable */
        }
    }, [theme]);

    // the server copy (applied right after sign-in) changes the page theme from outside this hook
    useEffect(() => {
        const sync = () => setTheme(read());
        window.addEventListener('lab:theme', sync);
        return () => window.removeEventListener('lab:theme', sync);
    }, []);

    const toggle = useCallback(() => setTheme((t) => {
        const next = t === 'dark' ? 'light' : 'dark';
        window.dispatchEvent(new CustomEvent('lab:pref', { detail: { theme: next } }));
        return next;
    }), []);
    return { theme, toggle };
}
