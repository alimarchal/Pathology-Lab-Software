import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ChevronRight, Monitor, Moon, Sun, Trash2 } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { useSettingTarget } from '@/layouts/SettingsLayout';
import { Avatar, Badge, Button, Input, SettingRow, SettingsGroup, Sheet, Switch, controlClass, useToast, SelectBox } from '@/components/ui';
import { TwoFactorPanel } from '@/components/account/TwoFactorPanel';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { deleteView, readViews, type SavedView } from '@/lib/preferences';
import { isUrduFontId, setUrduFont } from '@/lib/urduFont';
import { useTheme } from '@/lib/theme';
import { formatDate } from '@/lib/format';
import { cn } from '@/lib/cn';
import type { SharedProps } from '@/types/shared';

interface Props {
    notifications: { events: Record<string, Record<string, boolean>>; channels: string[] };
    branches: Array<{ id: string; name: string; code: string }>;
    default_branch_id: string | null;
    two_factor: { enabled: boolean; pending: boolean };
    sessions: { supported: boolean; items: Array<{ id: string; current: boolean; ip: string | null; device: string; last_active: string }> };
    urdu_font: { catalog: Array<{ id: string; label: string; label_ur: string }>; company: { font: string; user_override: boolean; enabled: boolean }; mine: { choice: string | null; effective: string } };
    password_rules: { min_length: number };
}

type SheetKey = 'password' | 'two_factor' | 'sessions' | 'shortcuts' | null;

function Group({ id, title, footer, children, testId }: { id?: string; title: string; footer?: string; children: ReactNode; testId?: string }) {
    return <div data-testid={testId}><SettingsGroup id={id} title={title} footer={footer}>{children}</SettingsGroup></div>;
}

/** A row that opens a sheet. */
function OpenRow({ id, label, help, children, onClick, testId }: { id?: string; label: string; help?: string; children?: ReactNode; onClick: () => void; testId?: string }) {
    return (
        <button id={id} type="button" onClick={onClick} className="flex min-h-12 w-full items-center gap-3 px-4 py-3 text-start transition data-[found]:bg-accent-soft first:rounded-t-2xl last:rounded-b-2xl hover:bg-hover sm:px-5" data-testid={testId}>
            <span className="min-w-0 flex-1">
                <span className="block text-[14px] font-medium text-ink">{label}</span>
                {help ? <span className="mt-0.5 block text-[13px] text-ink-3">{help}</span> : null}
            </span>
            {children}
            <ChevronRight className="size-4 shrink-0 text-ink-3 rtl:rotate-180" aria-hidden />
        </button>
    );
}

function Segmented<K extends string>({ value, onChange, items, label }: { value: K; onChange: (k: K) => void; items: ReadonlyArray<{ key: K; label: string; icon?: ReactNode }>; label: string }) {
    return (
        <div role="radiogroup" aria-label={label} className="inline-flex shrink-0 gap-0.5 rounded-[10px] bg-active p-0.5">
            {items.map((i) => (
                <button key={i.key} type="button" role="radio" aria-checked={value === i.key} onClick={() => onChange(i.key)}
                    className={cn('inline-flex min-h-9 items-center gap-1.5 rounded-lg px-3 text-[13px] font-medium transition', value === i.key ? 'bg-surface text-ink shadow-sm' : 'text-ink-2 hover:text-ink')}>
                    {i.icon}{i.label}
                </button>
            ))}
        </div>
    );
}

const SHORTCUTS: Array<{ keys: string[]; label: MessageKey }> = [
    { keys: ['Ctrl/⌘', 'K'], label: 'ms.sc.palette' }, { keys: ['/'], label: 'ms.sc.search' }, { keys: ['Enter'], label: 'ms.sc.open' },
    { keys: ['Ctrl/⌘', 'Enter'], label: 'ms.sc.newOrder' }, { keys: ['Alt', 'B'], label: 'ms.sc.quickBook' }, { keys: ['Esc'], label: 'ms.sc.close' }, { keys: ['Tab', 'Shift+Tab'], label: 'ms.sc.move' },
];

export default function AccountSettings(props: Props) {
    const { t, locale, setLocale } = useI18n();
    const toast = useToast();
    const { theme, toggle } = useTheme();
    const auth = usePage<SharedProps>().props.auth;
    useSettingTarget();
    const [sheet, setSheet] = useState<SheetKey>(null);
    const [events, setEvents] = useState(props.notifications.events);
    const [defBranch, setDefBranch] = useState(props.default_branch_id ?? '');
    const [fontChoice, setFontChoice] = useState(props.urdu_font.mine.choice ?? '');
    const [views, setViews] = useState<SavedView[]>(() => readViews());
    useEffect(() => {
        const sync = () => setViews(readViews());
        window.addEventListener('lab:views', sync);
        return () => window.removeEventListener('lab:views', sync);
    }, []);

    const fail = (e: unknown) => toast.error(e instanceof HttpError ? e.message : t('common.error'));

    const saveEvent = async (event: string, channel: string, on: boolean) => {
        const next = { ...events, [event]: { ...events[event], [channel]: on } };
        setEvents(next);
        try {
            await api.put('/lab/notifications/preferences', { preferences: { [event]: { [channel]: on } } });
            toast.success(t('ms.saved'));
        } catch (e) {
            setEvents(events);
            fail(e);
        }
    };

    const saveBranch = async (id: string) => {
        setDefBranch(id);
        try {
            await api.put('/account/default-branch', { branch_id: id });
            toast.success(t('ms.saved'));
        } catch (e) {
            setDefBranch(props.default_branch_id ?? '');
            fail(e);
        }
    };

    const saveFont = async (id: string) => {
        setFontChoice(id);
        try {
            await api.put('/settings/urdu-font/me', { font: id === '' ? null : id });
            const effective = id === '' ? props.urdu_font.company.font : id;
            if (isUrduFontId(effective)) setUrduFont(effective, locale === 'ur');
            toast.success(t('ms.saved'));
        } catch (e) {
            setFontChoice(props.urdu_font.mine.choice ?? '');
            fail(e);
        }
    };

    const eventKeys = Object.keys(events);
    const dateFmt = (iso: string) => formatDate(iso, true);

    return (
        <AppLayout title={t('ms.title')} narrow>
            <div className="flex flex-col gap-6">
                <div className="flex items-center gap-4" data-testid="ms-profile">
                    <Avatar name={auth?.user.name ?? '?'} size="lg" />
                    <div className="min-w-0">
                        <p className="truncate text-[16px] font-semibold text-ink">{auth?.user.name}</p>
                        <p className="truncate text-[13px] text-ink-3"><span className="ltr-iso">{auth?.user.email}</span>{auth?.roles[0] ? ` · ${auth.roles[0]}` : ''}</p>
                    </div>
                </div>

                <Group title={t('ms.g.look')} testId="ms-look">
                    <SettingRow id="language" label={t('ms.language')}><div className="flex sm:justify-end"><Segmented label={t('ms.language')} value={locale} onChange={(l) => setLocale(l)} items={[{ key: 'en', label: 'English' }, { key: 'ur', label: 'اردو' }]} /></div></SettingRow>
                    <SettingRow id="theme" label={t('ms.theme')}><div className="flex sm:justify-end"><Segmented label={t('ms.theme')} value={theme} onChange={(v) => { if (v !== theme) toggle(); }} items={[{ key: 'light', label: t('ms.theme.light'), icon: <Sun className="size-3.5" aria-hidden /> }, { key: 'dark', label: t('ms.theme.dark'), icon: <Moon className="size-3.5" aria-hidden /> }]} /></div></SettingRow>
                    <SettingRow label={t('ms.urduFont')} help={!props.urdu_font.company.enabled ? t('uf.systemUsed') : props.urdu_font.company.user_override ? t('ms.urduFontHint') : t('ms.urduFontLocked')}>
                        {props.urdu_font.company.enabled && props.urdu_font.company.user_override ? (
                            <SelectBox aria-label={t('ms.urduFont')} className={controlClass} value={fontChoice} onChange={(e) => void saveFont(e.target.value)}>
                                <option value="">{t('ms.urduFontCompany')}</option>
                                {props.urdu_font.catalog.map((c) => <option key={c.id} value={c.id}>{locale === 'ur' ? c.label_ur : c.label}</option>)}
                            </SelectBox>
                        ) : null}
                    </SettingRow>
                </Group>

                <Group title={t('ms.g.work')} testId="ms-work">
                    <SettingRow id="default_branch" label={t('ms.defaultBranch')} help={t('ms.defaultBranchHint')}>
                        {props.branches.length > 1 ? (
                            <SelectBox aria-label={t('ms.defaultBranch')} className={controlClass} value={defBranch} onChange={(e) => void saveBranch(e.target.value)}>
                                {props.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                            </SelectBox>
                        ) : <p className="text-[14px] text-ink-2 sm:text-end">{props.branches[0]?.name}</p>}
                    </SettingRow>
                    <div data-testid="ms-views" className="px-4 py-3 sm:px-5">
                        <p className="text-[14px] font-medium text-ink">{t('ms.views')}</p>
                        {views.length === 0 ? <p className="mt-0.5 text-[13px] text-ink-3">{t('ms.viewsNone')}</p> : (
                            <ul>
                                {views.map((v) => (
                                    <li key={v.id} className="flex min-h-10 items-center gap-3 text-[14px]">
                                        <Link href={`${v.path}${v.query ? `?${v.query}` : ''}`} className="min-w-0 flex-1 truncate text-accent hover:underline">{v.name}</Link>
                                        <button type="button" aria-label={t('ms.viewDelete', { name: v.name })} onClick={() => setViews(deleteView(v.id))} className="grid size-9 place-items-center rounded-full text-ink-3 hover:bg-hover hover:text-danger"><Trash2 className="size-4" aria-hidden /></button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </Group>

                <Group id="notifications" title={t('ms.g.notify')} footer={t('ms.notifyHint')} testId="ms-notify">
                    {eventKeys.length === 0 ? <p className="px-4 py-4 text-[14px] text-ink-3 sm:px-5">{t('ms.notifyNone')}</p> : (
                        <>
                            <div className="flex justify-end gap-3 px-4 py-2 text-[12px] font-medium text-ink-3 sm:px-5" aria-hidden>
                                {props.notifications.channels.map((c) => <span key={c} className="w-14 text-center">{t(`ms.ch.${c}` as MessageKey)}</span>)}
                            </div>
                            {eventKeys.map((e) => (
                                <div key={e} className="flex min-h-12 items-center gap-3 px-4 py-2 sm:px-5" data-testid={`ms-event-${e}`}>
                                    <span className="min-w-0 flex-1 text-[14px] text-ink">{t(`notif.event.${e}` as MessageKey)}</span>
                                    {props.notifications.channels.map((c) => <span key={c} className="flex w-14 justify-center"><Switch checked={events[e]?.[c] === true} onChange={(v) => void saveEvent(e, c, v)} label={`${t(`notif.event.${e}` as MessageKey)}: ${t(`ms.ch.${c}` as MessageKey)}`} /></span>)}
                                </div>
                            ))}
                        </>
                    )}
                </Group>

                <Group title={t('ms.g.security')} testId="ms-security">
                    <OpenRow id="password" label={t('ms.password')} onClick={() => setSheet('password')} testId="ms-password" />
                    <OpenRow id="two_factor" label={t('ms.twoFactor')} help={t('ms.twoFactorHint')} onClick={() => setSheet('two_factor')} testId="ms-2fa"><Badge tone={props.two_factor.enabled ? 'success' : 'neutral'}>{props.two_factor.enabled ? t('ad.on') : t('ad.off')}</Badge></OpenRow>
                    <OpenRow id="sessions" label={t('ms.sessions')} help={t('ms.sessionsHint')} onClick={() => setSheet('sessions')} testId="ms-sessions" />
                </Group>

                <Group title={t('ms.g.help')}>
                    <OpenRow id="shortcuts" label={t('ms.shortcuts')} onClick={() => setSheet('shortcuts')} testId="ms-shortcuts" />
                    <OpenRow label={t('ms.palette')} help={t('ms.paletteHint')} onClick={() => window.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true, bubbles: true }))} />
                </Group>
            </div>

            <PasswordSheet open={sheet === 'password'} onClose={() => setSheet(null)} minLength={props.password_rules.min_length} />
            <Sheet open={sheet === 'two_factor'} onClose={() => { setSheet(null); router.reload(); }} title={t('ms.twoFactor')} description={t('ad.tf.hint')}>
                <TwoFactorPanel enabled={props.two_factor.enabled} pending={props.two_factor.pending} />
            </Sheet>
            <SessionsSheet open={sheet === 'sessions'} onClose={() => setSheet(null)} sessions={props.sessions} fmt={dateFmt} />
            <Sheet open={sheet === 'shortcuts'} onClose={() => setSheet(null)} title={t('ms.shortcuts')}>
                <ul className="divide-y divide-line" data-testid="ms-shortcut-list">
                    {SHORTCUTS.map((s) => (
                        <li key={s.label} className="flex min-h-12 items-center justify-between gap-4 py-2">
                            <span className="text-[14px] text-ink">{t(s.label)}</span>
                            <span className="flex shrink-0 gap-1" dir="ltr">{s.keys.map((k) => <kbd key={k} className="rounded-md bg-active px-2 py-1 font-mono text-[12px] text-ink-2 ring-1 ring-line">{k}</kbd>)}</span>
                        </li>
                    ))}
                </ul>
            </Sheet>
        </AppLayout>
    );
}

function PasswordSheet({ open, onClose, minLength }: { open: boolean; onClose: () => void; minLength: number }) {
    const { t } = useI18n();
    const { data, setData, put, processing, errors, reset, transform } = useForm({ current_password: '', password: '', password_confirmation: '' });
    transform((d) => ({ ...d, from: 'account-settings' }));
    const submit = (e: FormEvent) => { e.preventDefault(); put('/account/password', { preserveScroll: true, onSuccess: () => { reset(); onClose(); } }); };
    return (
        <Sheet open={open} onClose={onClose} title={t('ms.password')} description={t('ad.pw.rules', { n: minLength })}>
            <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
                <Input label={t('ad.pw.current')} type="password" autoComplete="current-password" value={data.current_password} onChange={(e) => setData('current_password', e.target.value)} error={errors.current_password} required />
                <Input label={t('ad.pw.new')} type="password" autoComplete="new-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} required />
                <Input label={t('ad.pw.confirm')} type="password" autoComplete="new-password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} error={errors.password_confirmation} required />
                <div className="flex justify-end"><Button type="submit" variant="primary" loading={processing}>{t('ad.pw.submit')}</Button></div>
            </form>
        </Sheet>
    );
}

function SessionsSheet({ open, onClose, sessions, fmt }: { open: boolean; onClose: () => void; sessions: Props['sessions']; fmt: (iso: string) => string }) {
    const { t } = useI18n();
    const toast = useToast();
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const others = sessions.items.filter((s) => !s.current).length;
    const go = async (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(undefined);
        try {
            await api.post('/account/sessions/sign-out-others', { password });
            toast.success(t('ms.sessionsDone'));
            setPassword('');
            onClose();
            router.reload();
        } catch (err) {
            setError(err instanceof HttpError ? (err.firstErrors.password ?? err.message) : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Sheet open={open} onClose={onClose} title={t('ms.sessions')} description={t('ms.sessionsHint')}>
            {!sessions.supported ? <p className="text-[14px] text-ink-2">{t('ms.sessionsUnsupported')}</p> : (
                <ul className="mb-5 divide-y divide-line" data-testid="ms-session-list">
                    {sessions.items.map((s) => (
                        <li key={s.id} className="flex min-h-14 items-center gap-3 py-2">
                            <Monitor className="size-5 shrink-0 text-ink-3" aria-hidden />
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-[14px] font-medium text-ink">{s.device}{s.current ? <span className="ms-2 align-middle"><Badge tone="success">{t('ms.thisDevice')}</Badge></span> : null}</span>
                                <span className="block truncate text-[12px] text-ink-3" dir="ltr">{s.ip} · {fmt(s.last_active)}</span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {sessions.supported ? (
                <form onSubmit={go} className="flex flex-col gap-3" noValidate>
                    <Input label={t('ad.pw.current')} type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} error={error} required />
                    <Button type="submit" variant="danger" loading={busy} disabled={others === 0 || password === ''}>{t('ms.signOutOthers')}</Button>
                    {others === 0 ? <p className="text-[12px] text-ink-3">{t('ms.noOthers')}</p> : null}
                </form>
            ) : null}
        </Sheet>
    );
}
