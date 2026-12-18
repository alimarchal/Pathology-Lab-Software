import { useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { CornerDownLeft, Globe, KeyRound, Moon, Plus, Search, Sun, UserRound, type LucideIcon } from 'lucide-react';
import { api } from '@/lib/http';
import { ageLabel } from '@/lib/counter';
import { rememberPatient, useRecentPatients } from '@/lib/recentPatients';
import { navIcon, navLabelKey } from '@/lib/nav';
import { usePermission } from '@/lib/permissions';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';
import type { PatientCard } from '@/types/household';

interface Command {
    id: string;
    label: string;
    group: string;
    icon: LucideIcon;
    keywords?: string;
    /** Second line (patient: MRN, age, sex, phone hint). */
    meta?: string;
    /** Ctrl/Cmd+Enter (patient: start a new order for them). */
    alt?: () => void;
    /** Shown whatever the typed text is (patient hits are already matched by the server). */
    always?: boolean;
    run: () => void;
}

interface Props {
    open: boolean;
    onClose: () => void;
    onToggleTheme: () => void;
    isDark: boolean;
}

/** Ctrl/Cmd+K. "Go to" entries come from the server nav (already permission-filtered); actions are gated with usePermission(). */
export function CommandPalette({ open, onClose, onToggleTheme, isDark }: Props) {
    const { t, locale, setLocale } = useI18n();
    const { can } = usePermission();
    const nav = usePage<SharedProps>().props.nav;
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const input = useRef<HTMLInputElement>(null);
    const recent = useRecentPatients();
    const canFind = can('patients.view');
    const [hits, setHits] = useState<PatientCard[]>([]);
    const [found, setFound] = useState<'idle' | 'loading' | 'done' | 'error'>('idle');

    // one global patient search: phone, MRN, name or CNIC; the server matches (blind indexes), we only ask once the person pauses typing
    useEffect(() => {
        const term = query.trim();
        if (!open || !canFind || term.length < 2) {
            setHits([]);
            setFound('idle');
            return;
        }
        setFound('loading');
        const ac = new AbortController();
        const timer = window.setTimeout(() => {
            api.get<{ data: PatientCard[] }>('/lab/patients/search', { q: term, limit: 8, household: 0 }, ac.signal)
                .then((r) => { setHits(r.data); setFound('done'); })
                .catch(() => { if (!ac.signal.aborted) setFound('error'); });
        }, 200);
        return () => { window.clearTimeout(timer); ac.abort(); };
    }, [query, open, canFind]);

    const commands = useMemo<Command[]>(() => {
        const goTo = t('palette.goto');
        const actions = t('palette.actions');
        const list: Command[] = (nav?.items ?? []).map((n) => {
            const k = navLabelKey(n.key);
            return { id: n.key, label: k ? t(k) : n.label, group: goTo, icon: navIcon(n.key), run: () => router.visit(n.href) };
        });
        // Settings cards are reachable by name from anywhere ("Roles", "Price lists"...), without crowding the sidebar
        for (const g of (nav?.hub ?? []).filter((x) => x.key !== 'account')) {
            for (const i of g.items) list.push({ id: `hub-${i.key}`, label: t(`ad.settings.i.${i.key}` as MessageKey), group: goTo, icon: navIcon('settings'), keywords: 'settings setup', run: () => router.visit(i.href) });
        }
        // "New order" is already a sidebar entry (Go to), so only the patient shortcut is an extra action
        if (can('patients.create')) list.push({ id: 'new-patient', label: t('palette.newPatient'), group: actions, icon: Plus, keywords: 'create add register', run: () => router.visit('/patients/create') });
        list.push(
            { id: 'password', label: t('user.password'), group: actions, icon: KeyRound, keywords: 'account security', run: () => router.visit('/account/password') },
            { id: 'theme', label: isDark ? t('theme.light') : t('theme.dark'), group: actions, icon: isDark ? Sun : Moon, keywords: 'theme appearance', run: onToggleTheme },
            { id: 'lang', label: locale === 'en' ? 'اردو' : 'English', group: actions, icon: Globe, keywords: 'language urdu english', run: () => setLocale(locale === 'en' ? 'ur' : 'en') },
        );
        return list;
    }, [nav, can, isDark, onToggleTheme, t, locale, setLocale]);

    const patientCommands = useMemo<Command[]>(() => {
        if (!canFind) return [];
        const group = t('ux.search.patients');
        const open = (id: string, name: string, mrn: string, orderNext: boolean) => {
            rememberPatient({ id, name, mrn });
            router.visit(orderNext ? `/orders/create?patient=${id}` : `/patients/${id}`);
        };
        const mk = (id: string, name: string, mrn: string, meta: string, g: string): Command => ({
            id: `patient-${id}`, label: name, group: g, icon: UserRound, meta, always: true,
            run: () => open(id, name, mrn, false),
            alt: can('orders.create') ? () => open(id, name, mrn, true) : undefined,
        });
        if (query.trim().length >= 2) {
            return hits.map((p) => mk(p.id, p.name, p.mrn, [p.mrn, p.sex ? t(`patient.${p.sex}`) : '', ageLabel(p.dob), p.phone_hint ?? ''].filter(Boolean).join(' · '), group));
        }
        return query.trim() === '' ? recent.slice(0, 5).map((r) => mk(r.id, r.name, r.mrn, r.mrn, t('ux.search.recent'))) : [];
    }, [canFind, hits, recent, query, t, can]);

    const results = useMemo(() => {
        const q = query.trim().toLowerCase();
        const rest = q ? commands.filter((c) => `${c.label} ${c.keywords ?? ''}`.toLowerCase().includes(q)) : commands;
        return [...patientCommands, ...rest];
    }, [commands, query, patientCommands]);

    useEffect(() => {
        if (open) {
            setQuery('');
            setIndex(0);
            window.setTimeout(() => input.current?.focus(), 0);
        }
    }, [open]);

    useEffect(() => setIndex(0), [query]);

    if (!open) return null;

    const run = (c: Command | undefined) => {
        if (!c) return;
        onClose();
        c.run();
    };

    const onKeyDown = (e: React.KeyboardEvent) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setIndex((i) => Math.min(i + 1, results.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setIndex((i) => Math.max(i - 1, 0));
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const c = results[index];
            if ((e.ctrlKey || e.metaKey) && c?.alt) {
                onClose();
                c.alt();
            } else run(c);
        } else if (e.key === 'Escape') {
            onClose();
        }
    };

    return (
        <div className="no-print fixed inset-0 z-[60] flex items-start justify-center px-4 pt-[14vh]" onKeyDown={onKeyDown}>
            <div className="anim-fade absolute inset-0 bg-black/30 backdrop-blur-[2px]" onClick={onClose} aria-hidden />
            <div role="dialog" aria-modal="true" aria-label={t('palette.title')} className="anim-pop relative w-full max-w-xl overflow-hidden rounded-2xl bg-surface shadow-[var(--shadow-lg)]">
                <div className="flex items-center gap-3 border-b border-line px-4">
                    <Search className="size-[18px] text-ink-3" aria-hidden />
                    <input
                        ref={input}
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={canFind ? t('palette.searchAll') : t('palette.search')}
                        aria-label={canFind ? t('palette.searchAll') : t('palette.search')}
                        role="combobox"
                        aria-expanded="true"
                        aria-controls="palette-list"
                        aria-activedescendant={results[index] ? `palette-${results[index].id}` : undefined}
                        className="h-14 flex-1 bg-transparent text-[15px] text-ink outline-none placeholder:text-ink-3 focus-visible:!shadow-none"
                    />
                    <kbd className="rounded-md bg-active px-1.5 py-0.5 text-[11px] text-ink-2">esc</kbd>
                </div>
                <ul id="palette-list" role="listbox" aria-label={t('palette.title')} className="max-h-[360px] overflow-auto p-2">
                    {found === 'loading' && patientCommands.length === 0 ? <li role="presentation" className="px-3 py-2 text-[13px] text-ink-3">{t('ux.search.searching')}</li> : null}
                    {found === 'error' ? <li role="alert" className="px-3 py-2 text-[13px] text-danger">{t('ux.search.error')}</li> : null}
                    {canFind && found === 'done' && hits.length === 0 ? (
                        <li role="presentation" className="px-3 py-3 text-[13px] text-ink-2" data-testid="search-none">
                            <p className="font-medium text-ink">{t('ux.search.none', { q: query.trim() })}</p>
                            <p className="mt-0.5 text-ink-3">{t('ux.search.noneHint')}</p>
                            {can('patients.create') ? <button type="button" onClick={() => { onClose(); router.visit('/patients/create'); }} className="mt-2 inline-flex h-8 items-center gap-1.5 rounded-[10px] bg-accent-solid px-3 text-[13px] font-medium text-white"><Plus className="size-4" aria-hidden />{t('ux.search.register')}</button> : null}
                        </li>
                    ) : null}
                    {results.length === 0 && !(canFind && found === 'done' && hits.length === 0) ? (
                        <li role="presentation" className="px-3 py-8 text-center text-[13px] text-ink-3">
                            {t('palette.none', { q: query })}
                        </li>
                    ) : null}
                    {results.map((c, i) => {
                        const showGroup = i === 0 || results[i - 1]?.group !== c.group;
                        return [
                            showGroup ? (
                                <li key={`g-${c.group}`} role="presentation" className="px-3 pt-2 pb-1 text-xs font-medium text-ink-3">
                                    {c.group}
                                </li>
                            ) : null,
                            <li
                                key={c.id}
                                id={`palette-${c.id}`}
                                role="option"
                                aria-selected={i === index}
                                onMouseMove={() => setIndex(i)}
                                onClick={() => run(c)}
                                className={cn('flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-start text-sm', c.meta ? 'min-h-12 py-1.5' : 'h-10', i === index ? 'bg-accent-solid text-white' : 'text-ink')}
                            >
                                <c.icon className={cn('size-4', i === index ? 'text-white' : 'text-ink-3')} aria-hidden />
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate">{c.label}</span>
                                    {c.meta ? <span className={cn('block truncate text-xs', i === index ? 'text-white/85' : 'text-ink-3')}>{c.meta}</span> : null}
                                </span>
                                {i === index ? <CornerDownLeft className="size-3.5 opacity-80 rtl:-scale-x-100" aria-hidden /> : null}
                            </li>,
                        ];
                    })}
                </ul>
                {canFind ? <p className="border-t border-line px-4 py-2 text-xs text-ink-3">{t('ux.search.keys')}</p> : null}
            </div>
        </div>
    );
}
