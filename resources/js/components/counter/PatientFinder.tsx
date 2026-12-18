import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';
import { AlertTriangle, History, Plus, Search, UserRound, UsersRound } from 'lucide-react';
import { Badge, Button } from '@/components/ui';
import { FlagBadges } from '@/components/counter/CounterBits';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { ltr, tIso } from '@/lib/i18n/iso';
import { formatDate } from '@/lib/format';
import { ageLabel, useMoney } from '@/lib/counter';
import { usePermission } from '@/lib/permissions';
import { cn } from '@/lib/cn';
import { clearRecentPatients, rememberPatient, useRecentPatients, type RecentPatient } from '@/lib/recentPatients';
import type { PatientCard } from '@/types/household';

/** One patient as a selectable card: identity, relation, last visit, what they owe. Used by the finder, the family strip and the Family tab. */
export function PatientCardBody({ p }: { p: PatientCard }) {
    const { t } = useI18n();
    const money = useMoney();
    const owes = Number(p.balance_due) > 0;
    return (
        <>
            <span className={cn('grid size-10 shrink-0 place-items-center rounded-full', p.sex === 'female' ? 'bg-warning-soft text-warning' : 'bg-accent-soft text-accent')} aria-hidden>
                <UserRound className="size-5" />
            </span>
            <span className="min-w-0 flex-1 text-start">
                <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="truncate text-[15px] font-semibold text-ink">{p.name}</span>
                    {p.relation && p.household_id ? <Badge tone="accent">{t(`hh.rel.${p.relation}` as MessageKey)}</Badge> : null}
                    {p.is_guardian ? <Badge tone="neutral">{t('hh.card.guardian')}</Badge> : null}
                </span>
                <span className="mt-0.5 block text-[13px] text-ink-2">
                    {p.sex ? t(`patient.${p.sex}`) : ''} · {ageLabel(p.dob)} · <span className="ltr-iso">{p.mrn}</span>
                </span>
                <span className="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-ink-3">
                    <span>{p.last_visit_at ? tIso('hh.card.lastVisit', { date: formatDate(p.last_visit_at) }, ['date']) : t('hh.card.noVisit')}</span>
                    {owes ? <Badge tone="danger">{tIso('hh.card.owes', { amount: money(p.balance_due) }, ['amount'])}</Badge> : null}
                    <FlagBadges vip={p.is_vip} infectious={p.is_infectious_risk} pregnant={p.is_pregnant} />
                </span>
                {p.alert_note ? <span className="mt-1 flex items-center gap-1 text-xs text-warning"><AlertTriangle className="size-3.5" aria-hidden />{p.alert_note}</span> : null}
            </span>
        </>
    );
}

interface Props {
    onSelect: (p: PatientCard) => void;
    onAddFamily: (anchor: PatientCard) => void;
    onNewPatient?: () => void;
    /** Recent patients (this device, this user) as one-click chips while the box is empty. */
    onPickRecent?: (r: RecentPatient) => void;
    autoFocus?: boolean;
}

type Group = { id: string; label: string; phone: string | null; cards: PatientCard[] };

/**
 * Counter patient search. Phone, MRN or name; every hit comes with its household so one phone number shows the whole family as cards.
 * Keyboard only: type, ArrowDown into the cards, arrows move, Enter picks, Escape returns to the box.
 */
export function PatientFinder({ onSelect: select, onAddFamily, onNewPatient, onPickRecent, autoFocus }: Props) {
    const { t } = useI18n();
    const { can } = usePermission();
    const inputId = useId();
    const listId = useId();
    const [q, setQ] = useState('');
    const [cards, setCards] = useState<PatientCard[]>([]);
    const [state, setState] = useState<'idle' | 'loading' | 'done' | 'error'>('idle');
    const recent = useRecentPatients();
    const onSelect = (c: PatientCard) => {
        rememberPatient(c);
        select(c);
    };
    const box = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (autoFocus) box.current?.focus();
    }, [autoFocus]);

    useEffect(() => {
        const term = q.trim();
        if (term.length < 2) {
            setCards([]);
            setState('idle');
            return;
        }
        setState('loading');
        const ac = new AbortController();
        const timer = window.setTimeout(() => {
            api.get<{ data: PatientCard[] }>('/lab/patients/search', { q: term, limit: 12 }, ac.signal)
                .then((r) => {
                    setCards(r.data);
                    setState('done');
                })
                .catch(() => {
                    if (!ac.signal.aborted) setState('error');
                });
        }, 220);
        return () => {
            window.clearTimeout(timer);
            ac.abort();
        };
    }, [q]);

    // one group per household (family on one number), people without a household stand alone, direct hits first
    const groups: Group[] = [];
    for (const c of cards) {
        const key = c.household_id ?? `solo:${c.id}`;
        let g = groups.find((x) => x.id === key);
        if (!g) {
            g = { id: key, label: c.household_id ? 'family' : 'solo', phone: c.phone_hint, cards: [] };
            groups.push(g);
        }
        g.cards.push(c);
        g.phone ??= c.phone_hint;
    }

    const focusCard = (delta: number | 'first') => {
        const buttons = Array.from(list.current?.querySelectorAll<HTMLElement>('[data-card]') ?? []);
        if (buttons.length === 0) return;
        const at = buttons.indexOf(document.activeElement as HTMLElement);
        const next = delta === 'first' ? 0 : Math.max(0, Math.min(buttons.length - 1, at + delta));
        if (delta !== 'first' && at + delta < 0) box.current?.focus();
        else buttons[next]?.focus();
    };

    const onInputKey = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            focusCard('first');
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const only = cards.length === 1 ? cards[0] : cards.filter((c) => c.matched).length === 1 ? cards.find((c) => c.matched) : undefined;
            if (only && state === 'done') onSelect(only);
        }
    };
    const onListKey = (e: KeyboardEvent<HTMLDivElement>) => {
        if (e.key === 'ArrowDown' || e.key === 'ArrowRight') {
            e.preventDefault();
            focusCard(1);
        } else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') {
            e.preventDefault();
            focusCard(-1);
        } else if (e.key === 'Escape') {
            box.current?.focus();
        } else if ((e.key === 'Enter' || e.key === ' ') && (e.target as HTMLElement).dataset.patientId) {
            e.preventDefault();
            const hit = cards.find((c) => c.id === (e.target as HTMLElement).dataset.patientId);
            if (hit) onSelect(hit);
        }
    };

    return (
        <div data-testid="patient-finder">
            <label htmlFor={inputId} className="mb-1.5 block text-[13px] font-medium text-ink-2">
                {t('hh.find.label')} <span className="text-danger" aria-hidden>*</span>
            </label>
            <div className="relative">
                <Search className="pointer-events-none absolute start-3.5 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                <input
                    id={inputId}
                    ref={box}
                    type="search"
                    inputMode="search"
                    autoComplete="off"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    onKeyDown={onInputKey}
                    placeholder={t('hh.find.placeholder')}
                    aria-describedby={`${inputId}-hint`}
                    role="combobox"
                    aria-expanded={groups.length > 0}
                    aria-haspopup="listbox"
                    aria-autocomplete="list"
                    aria-controls={groups.length > 0 ? listId : undefined}
                    data-testid="patient-search"
                    className="h-11 w-full rounded-[10px] bg-surface-2 ps-10 pe-3 text-[15px] text-ink outline-none ring-1 ring-line placeholder:text-ink-3 focus:ring-2 focus:ring-accent"
                />
            </div>
            <p id={`${inputId}-hint`} className="mt-1.5 text-xs text-ink-3">{t('hh.find.hint')}</p>
            {state === 'idle' && onPickRecent && recent.length > 0 ? (
                <div className="mt-3" data-testid="recent-patients">
                    <div className="mb-1.5 flex items-center justify-between gap-2">
                        <p className="inline-flex items-center gap-1.5 text-xs font-medium text-ink-3"><History className="size-3.5" aria-hidden />{t('ux.recent.title')}</p>
                        <button type="button" onClick={clearRecentPatients} className="rounded text-xs text-ink-3 hover:text-ink hover:underline">{t('ux.recent.clear')}</button>
                    </div>
                    <ul className="flex flex-wrap gap-2">
                        {recent.slice(0, 6).map((r) => (
                            <li key={r.id}>
                                <button type="button" onClick={() => { rememberPatient(r); onPickRecent(r); }} className="inline-flex h-10 items-center gap-2 rounded-full bg-surface-2 px-3.5 text-[14px] text-ink ring-1 ring-line hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent" data-testid="recent-chip">
                                    <UserRound className="size-4 text-ink-3" aria-hidden />
                                    <span>{r.name}</span>
                                    {r.mrn ? <span className="ltr-iso text-xs text-ink-3">{r.mrn}</span> : null}
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : null}
            <p className="sr-only" role="status" aria-live="polite">{state === 'done' ? t('hh.find.count', { n: cards.length }) : state === 'loading' ? t('hh.find.searching') : ''}</p>

            {state === 'done' && cards.length === 0 ? (
                <div className="mt-3 rounded-xl bg-surface-2 px-4 py-5 text-center" data-testid="patient-none">
                    <p className="text-[14px] font-medium text-ink">{t('hh.find.none', { q: q.trim() })}</p>
                    <p className="mt-1 text-[13px] text-ink-3">{t('hh.find.noneHint')}</p>
                    {onNewPatient && can('patients.create') ? <div className="mt-3"><Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={onNewPatient}>{t('hh.find.new')}</Button></div> : null}
                </div>
            ) : null}
            {state === 'error' ? <p role="alert" className="mt-3 text-[13px] text-danger">{t('common.loadError')}</p> : null}

            {groups.length > 0 ? (
                <div id={listId} ref={list} onKeyDown={onListKey} className="mt-3 flex flex-col gap-3" data-testid="patient-results">
                    {groups.map((g) => (
                        <div key={g.id} className="rounded-xl bg-surface-2 p-2" data-testid={g.label === 'family' ? 'household-group' : 'solo-group'}>
                            {g.label === 'family' ? (
                                <div className="flex flex-wrap items-center justify-between gap-2 px-2 pb-2 pt-1">
                                    <span className="inline-flex items-center gap-2 text-[13px] font-medium text-ink-2">
                                        <UsersRound className="size-4" aria-hidden />
                                        {tIso('hh.find.family', { phone: g.phone ?? '' }, ['phone'])} · {t('hh.find.people', { n: g.cards.length })}
                                    </span>
                                    {can('patients.create') ? (
                                        <Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={() => onAddFamily(g.cards[0]!)} data-testid="add-family">{t('hh.find.addFamily')}</Button>
                                    ) : null}
                                </div>
                            ) : null}
                            <ul role="listbox" aria-label={g.label === 'family' ? t('hh.find.family', { phone: ltr(g.phone ?? '') }) : t('hh.find.label')} className="grid gap-2 md:grid-cols-2">
                                {g.cards.map((c) => (
                                    <li
                                        key={c.id}
                                        role="option"
                                        aria-selected={false}
                                        tabIndex={0}
                                        data-card
                                        data-testid="patient-option"
                                        data-patient-id={c.id}
                                        onClick={() => onSelect(c)}
                                        className={cn(
                                            'flex w-full cursor-pointer items-start gap-3 rounded-xl bg-surface p-3 text-start shadow-sm transition hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent',
                                            c.matched && g.cards.some((x) => !x.matched) ? 'ring-2 ring-accent' : 'ring-1 ring-line',
                                        )}
                                    >
                                        <PatientCardBody p={c} />
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ))}
                </div>
            ) : null}

            {state === 'done' && cards.length > 0 && onNewPatient && can('patients.create') ? (
                <div className="mt-3"><Button size="sm" icon={<Plus className="size-4" aria-hidden />} onClick={onNewPatient}>{t('hh.find.new')}</Button></div>
            ) : null}
        </div>
    );
}
