import { useEffect, type ReactNode } from 'react';
import { ensureUrduFont } from '@/lib/urduFont';

/** A run of Latin letters/digits with the joiners lab text uses (8.5 g/dL, Hb, 10-20, 5.0%). */
const LATIN = /[A-Za-z0-9µ][A-Za-z0-9µ.,%/+\-_^×]*(?:[ \u00a0]+[A-Za-z0-9µ][A-Za-z0-9µ.,%/+\-_^×]*)*/g;

/** Wrap Latin runs (parameter codes, numbers, units) of Urdu text in <bdi dir="ltr"> so they keep their order inside RTL (addendum 17b). */
export function isolateLatin(text: string): ReactNode[] {
    const out: ReactNode[] = [];
    let last = 0;
    let n = 0;
    for (const m of text.matchAll(LATIN)) {
        const start = m.index ?? 0;
        let run = m[0];
        const trail = /[.,]+$/.exec(run);
        if (trail) run = run.slice(0, run.length - trail[0].length);
        if (run === '') continue;
        if (start > last) out.push(text.slice(last, start));
        out.push(
            <bdi key={n++} dir="ltr">
                {run}
            </bdi>,
        );
        last = start + run.length;
    }
    if (last < text.length) out.push(text.slice(last));
    return out;
}

/** Text of one language in its own direction and font. Urdu: RTL, Nastaliq stack, Latin runs isolated. Newlines are kept (doctor note lines). */
export function LangText({ lang, text, className }: { lang: 'en' | 'ur'; text: string; className?: string }) {
    useEffect(() => {
        if (lang === 'ur') ensureUrduFont(); // fetch the Urdu font even while the UI is English
    }, [lang]);
    if (lang === 'ur') {
        return (
            <p dir="rtl" lang="ur" className={`ai-ur whitespace-pre-line ${className ?? ''}`}>
                {isolateLatin(text)}
            </p>
        );
    }
    return (
        <p dir="ltr" lang="en" className={`whitespace-pre-line ${className ?? ''}`}>
            {text}
        </p>
    );
}
