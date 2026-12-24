import { lazy, Suspense, useCallback, useEffect, useState } from 'react';
import { CircleHelp } from 'lucide-react';
import { IconButton } from '@/components/ui';
import { useI18n } from '@/lib/i18n';

const HelpDialog = lazy(() => import('@/components/shell/HelpDialog'));
const OPEN = 'lab:help';

/** Opens the help at a topic; without one, at the topic of the page on screen. */
export function openHelp(topic?: string): void {
    window.dispatchEvent(new CustomEvent(OPEN, { detail: topic }));
}

/** The question mark in the top bar, the "?" key and the dialog. The dialog and its texts are loaded when the help is opened for the first time. */
export function HelpButton() {
    const { t } = useI18n();
    const [state, setState] = useState<{ topic?: string } | null>(null);
    const close = useCallback(() => setState(null), []);

    useEffect(() => {
        const onOpen = (e: Event) => setState({ topic: (e as CustomEvent<string | null>).detail ?? undefined });
        const onKey = (e: KeyboardEvent) => {
            const el = e.target as HTMLElement | null;
            const typing = el !== null && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
            if (!['?', '؟'].includes(e.key) || e.ctrlKey || e.metaKey || e.altKey || typing || document.querySelector('[aria-modal="true"]')) return;
            e.preventDefault();
            openHelp();
        };
        window.addEventListener(OPEN, onOpen);
        window.addEventListener('keydown', onKey);
        return () => {
            window.removeEventListener(OPEN, onOpen);
            window.removeEventListener('keydown', onKey);
        };
    }, []);

    return (
        <>
            <IconButton label={t('help.open')} title={`${t('help.open')} (?)`} icon={<CircleHelp className="size-[18px]" aria-hidden />} onClick={() => openHelp()} aria-keyshortcuts="?" aria-haspopup="dialog" data-testid="help-button" />
            {state ? <Suspense fallback={null}><HelpDialog topic={state.topic} onClose={close} /></Suspense> : null}
        </>
    );
}
