import { useCallback, useEffect, useMemo, useRef, useState, type MouseEvent } from 'react';
import { router, usePage } from '@inertiajs/react';
import { ArrowUpRight, BookOpen, ChevronLeft, ChevronRight, CircleHelp, Download, List, Search } from 'lucide-react';
import { Button, EmptyState, Input, Sheet, Skeleton } from '@/components/ui';
import { buttonClass } from '@/components/ui/Button';
import { normalizeSearch } from '@/lib/admin/settingsSearch';
import { cn } from '@/lib/cn';
import { api } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import '../../../css/help.css';

interface Topic {
    id: string;
    chapter: string;
    title: string;
    /** Extra search words: the title in the other language, Roman Urdu. */
    words: string;
    /** Its page in this person's manual. */
    page: number;
    /** The screen it is about, when this person may open it. */
    href?: string;
    html: string;
}
interface Help {
    /** Screen (Inertia component) to topic. */
    pages: Record<string, string>;
    chapters: Array<{ id: string; title: string }>;
    topics: Topic[];
}

/** Every word must occur somewhere; hits in the title come first, then hits in the search words. "reports" also finds "report". */
function search(index: ReadonlyArray<{ topic: Topic; places: string[] }>, query: string): Topic[] {
    const terms = normalizeSearch(query).split(' ').filter(Boolean).map((w) => (w.length > 3 ? w.replace(/s$/, '') : w));
    const rank = (places: string[]) => places.findIndex((s) => terms.every((w) => s.includes(w)));
    return index.map((e) => ({ topic: e.topic, rank: rank(e.places) })).filter((e) => e.rank >= 0).sort((a, b) => a.rank - b.rank).map((e) => e.topic);
}

/** The user guide inside the app: list and search at the start side, the topic beside it (one after the other on phones). The server sends only the topics this person may see. */
export default function HelpDialog({ topic: asked, onClose }: { topic?: string; onClose: () => void }) {
    const { t, locale } = useI18n();
    const { component } = usePage();
    const [help, setHelp] = useState<Help | null>(null);
    const [failed, setFailed] = useState(false);
    const [chosen, setChosen] = useState(asked);
    const [query, setQuery] = useState('');
    const [list, setList] = useState(false); // phones: the list instead of the topic
    const [zoom, setZoom] = useState<{ src: string; alt: string } | null>(null);
    const [manual, setManual] = useState(false);
    const article = useRef<HTMLDivElement>(null);
    const rows = useRef<HTMLDivElement>(null);

    useEffect(() => setChosen(asked), [asked]);
    useEffect(() => {
        const ac = new AbortController();
        setHelp(null);
        setFailed(false);
        api.get<Help>('/help/topics', { lang: locale }, ac.signal).then(setHelp).catch(() => ac.signal.aborted || setFailed(true));
        return () => ac.abort();
    }, [locale]);

    const topics = useMemo(() => help?.topics ?? [], [help]);
    const index = useMemo(() => topics.map((topic) => {
        const words = `${topic.title} ${topic.words}`;
        return { topic, places: [topic.title, words, `${words} ${topic.html.replace(/<[^>]+>/g, ' ')}`].map(normalizeSearch) };
    }), [topics]);
    const found = query.trim() ? search(index, query) : null;
    const id = chosen ?? help?.pages[component];
    const at = Math.max(0, topics.findIndex((x) => x.id === id));
    const topic = topics[at];

    const show = (next: string) => {
        setChosen(next);
        setList(false);
    };
    useEffect(() => {
        article.current?.scrollTo(0, 0); // braces: Chrome returns a promise here, React would take it for a cleanup
    }, [topic]);
    useEffect(() => {
        if (query) rows.current?.scrollTo(0, 0); // the best hits are on top
        else rows.current?.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest' });
    }, [topic, list, query]);

    const onArticleClick = (e: MouseEvent) => {
        const el = e.target as HTMLElement;
        const link = el.closest('a')?.getAttribute('href');
        const picture = el.closest('[data-zoom]')?.querySelector('img');
        if (link?.startsWith('#')) {
            e.preventDefault();
            show(link.slice(1));
        } else if (picture) {
            setZoom({ src: picture.src, alt: picture.alt });
        }
    };

    // Escape reaches every open layer: only the top one closes. The function stays the same, or the sheet would take the focus back on every change.
    const layer = useRef({ manual, zoom });
    layer.current = { manual, zoom };
    const close = useCallback(() => {
        if (layer.current.manual) setManual(false);
        else if (layer.current.zoom) setZoom(null);
        else onClose();
    }, [onClose]);

    const row = (x: Topic) => (
        <li key={x.id}>
            <button
                type="button"
                onClick={() => show(x.id)}
                aria-current={x === topic || undefined}
                className={cn('w-full rounded-[10px] px-3 py-2 text-start text-[14px] leading-snug transition', x === topic ? 'bg-accent-soft font-medium text-accent' : 'text-ink-2 hover:bg-hover')}
            >
                {x.title}
            </button>
        </li>
    );
    const pdf = `/help/manual?lang=${locale}`;

    return (
        <Sheet open large onClose={close} title={t('help.title')}>
            <div className="help-body" data-testid="help-dialog">
                {failed ? (
                    <div className="flex-1"><EmptyState icon={CircleHelp} title={t('help.failed')} /></div>
                ) : !topic ? (
                    <div className="flex flex-1 flex-col gap-3 p-6">{[1, 2, 3, 4, 5, 6].map((i) => <Skeleton key={i} className="h-5 w-full" />)}</div>
                ) : (
                    <>
                        <nav aria-label={t('help.topics')} className={cn('flex min-h-0 flex-col border-line md:w-72 md:shrink-0 md:border-e lg:w-80', list ? 'max-md:flex-1' : 'max-md:hidden')}>
                            <div className="help-search relative px-4 pt-1 pb-3">
                                <Search className="pointer-events-none absolute start-7 top-4 z-10 size-4 text-ink-3" aria-hidden />
                                <Input
                                    type="search" autoComplete="off" className="ps-9" label={t('help.search')} placeholder={t('help.search')} value={query} onChange={(e) => setQuery(e.target.value)} data-testid="help-search"
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter' && found?.[0]) show(found[0].id);
                                    }}
                                />
                            </div>
                            <div ref={rows} className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-3 pb-6">
                                {found ? (
                                    found.length ? <ul className="flex flex-col gap-0.5" data-testid="help-found">{found.map(row)}</ul> : <p role="status" className="px-3 py-6 text-center text-[14px] text-ink-3">{t('help.none')}</p>
                                ) : (
                                    help?.chapters.map((c) => (
                                        <section key={c.id} className="mb-4">
                                            <h3 className="px-3 pb-1 text-[12px] font-semibold text-ink-3">{c.title}</h3>
                                            <ul className="flex flex-col gap-0.5">{topics.filter((x) => x.chapter === c.id).map(row)}</ul>
                                        </section>
                                    ))
                                )}
                            </div>
                        </nav>
                        <div ref={article} tabIndex={0} className={cn('min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain px-5 pb-8 focus-visible:shadow-none sm:px-8', list && 'max-md:hidden')}>
                            <div className="flex flex-wrap items-center gap-2 pt-1 pb-5">
                                <Button size="sm" icon={<List className="size-4" aria-hidden />} onClick={() => setList(true)} className="md:hidden" data-testid="help-list">{t('help.topics')}</Button>
                                {topic.href ? (
                                    <Button
                                        size="sm" icon={<ArrowUpRight className="size-4 rtl:-scale-x-100" aria-hidden />} data-testid="help-open-page" className="bg-accent-soft! text-accent! shadow-none!"
                                        onClick={() => {
                                            onClose();
                                            router.visit(topic.href ?? '/');
                                        }}
                                    >
                                        {t('help.page')}
                                    </Button>
                                ) : null}
                                <Button size="sm" icon={<BookOpen className="size-4" aria-hidden />} onClick={() => setManual(true)} data-testid="help-manual">{t('help.manual')}</Button>
                            </div>
                            <p className="text-[13px] text-ink-3">{help?.chapters.find((c) => c.id === topic.chapter)?.title}</p>
                            <h2 className="help-title text-[24px] font-bold tracking-tight text-ink" data-testid="help-topic">{topic.title}</h2>
                            {/* our own text, built from docs/guides/client by scripts/guide/build.mjs */}
                            <div className="help-text" onClick={onArticleClick} dangerouslySetInnerHTML={{ __html: topic.html }} />
                            <div className="mt-10 grid gap-3 border-t border-line pt-5 sm:grid-cols-2">
                                {([['help.previous', topics[at - 1], ChevronLeft], ['help.next', topics[at + 1], ChevronRight]] as const).map(([label, x, Icon], i) =>
                                    x ? (
                                        <button key={label} type="button" onClick={() => show(x.id)} data-testid={label} className={cn('flex items-center gap-3 rounded-[14px] bg-active px-4 py-3 text-start transition hover:bg-hover', i === 1 && 'flex-row-reverse text-end sm:col-start-2')}>
                                            <Icon className="size-5 shrink-0 text-accent rtl:rotate-180" aria-hidden />
                                            <span className="min-w-0 flex-1">
                                                <span className="block text-[12px] text-ink-3">{t(label)}</span>
                                                <span className="block text-[14px] font-medium text-ink">{x.title}</span>
                                            </span>
                                        </button>
                                    ) : null,
                                )}
                            </div>
                        </div>
                        {zoom ? (
                            <button type="button" onClick={() => setZoom(null)} aria-label={t('common.close')} data-testid="help-zoom" className="anim-fade absolute inset-0 z-10 overflow-auto bg-surface p-3 sm:p-5">
                                <img src={zoom.src} alt={zoom.alt} className="m-auto max-w-none max-md:h-[78dvh] md:max-h-full md:w-auto md:max-w-full" />
                            </button>
                        ) : null}
                        <Sheet open={manual} onClose={close} wide title={t('help.manual')} footer={<a href={`${pdf}&download=1`} download className={buttonClass()}><Download className="size-4" aria-hidden />{t('cn.print.download')}</a>}>
                            <iframe title={t('help.manual')} src={`${pdf}#page=${topic.page}`} className="h-[70dvh] w-full rounded-xl border border-line" data-testid="help-manual-frame" />
                        </Sheet>
                    </>
                )}
            </div>
        </Sheet>
    );
}
