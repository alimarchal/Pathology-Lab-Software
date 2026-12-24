import { useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { ChevronDown, ChevronRight, ChevronsDownUp, ChevronsUpDown, ListTree, Pencil, Plus, ScrollText, Search } from 'lucide-react';
import { Amount, BooksPage, ErrorBox, SkeletonBlock } from '@/components/books/kit';
import { RowActions } from '@/components/datalist/RowActions';
import { AsyncSelect, FormAlert, useApiForm, useConfirm, type AsyncOption } from '@/components/form';
import { Badge, Button, Card, Checkbox, EmptyState, IconButton, Input, Select, Sheet, Switch, Tabs, Textarea, useToast } from '@/components/ui';
import { ACC, accountName, BIG, CASH_FLOWS, cents, fromCents, SECTIONS, today, useApi, useBooksCan, useBranches, type Account, type Paged } from '@/lib/accounting';
import { accountLoader } from '@/lib/accountingLoaders';
import type { TrialBalanceData } from '@/lib/accountingReports';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { en } from '@/lib/i18n/en';

interface Role {
    id: string;
    role: string;
    branch_id: string | null;
    department_id: string | null;
    account: { id: string; code: string; name: string } | null;
}

interface Node {
    account: Account;
    children: Node[];
    /** signed in the account's own normal-balance direction (cents) */
    own: number;
    total: number;
}

const TYPE_TONE: Record<string, 'accent' | 'warning' | 'success' | 'danger' | 'neutral'> = { ASSET: 'accent', LIABILITY: 'warning', EQUITY: 'neutral', INCOME: 'success', EXPENSE: 'danger' };

function build(accounts: Account[], balances: Map<string, number>): Node[] {
    const byParent = new Map<string | null, Account[]>();
    for (const a of accounts) byParent.set(a.parent_id, [...(byParent.get(a.parent_id) ?? []), a]);
    const make = (a: Account): Node => {
        const children = (byParent.get(a.id) ?? []).sort((x, y) => x.code.localeCompare(y.code, undefined, { numeric: true })).map(make);
        const own = balances.get(a.id) ?? 0;
        // a child with the opposite normal balance (contra account) reduces its parent's figure
        const total = own + children.reduce((s, c) => s + (c.account.normal_balance === a.normal_balance ? c.total : -c.total), 0);
        return { account: a, children, own, total };
    };
    return (byParent.get(null) ?? []).sort((x, y) => x.code.localeCompare(y.code, undefined, { numeric: true })).map(make);
}

function matches(n: Node, q: string): boolean {
    const a = n.account;
    return a.code.toLowerCase().includes(q) || a.name.toLowerCase().includes(q) || (a.name_ur ?? '').includes(q) || n.children.some((c) => matches(c, q));
}

export default function Accounts() {
    const { t } = useI18n();
    const can = useBooksCan();
    const list = useApi<Paged<Account>>(`${ACC}/accounts`, { per_page: BIG, include: 'type', sort: 'code' });
    const tb = useApi<TrialBalanceData>(can.reports ? `${ACC}/reports/trial-balance` : null, { from: '2000-01-01', to: today(), branch_id: 'all', include_zero: 1 });
    const roles = useApi<{ data: Role[] }>(`${ACC}/roles`);
    const [tab, setTab] = useState<'chart' | 'roles'>('chart');
    const [q, setQ] = useState('');
    const [showInactive, setShowInactive] = useState(false);
    const [open, setOpen] = useState<Set<string> | null>(null);
    const [edit, setEdit] = useState<Account | null>(null);
    const [adding, setAdding] = useState<Account | 'root' | null>(null);

    const accounts = list.data?.data ?? [];
    const balances = useMemo(() => {
        const m = new Map<string, number>();
        const byId = new Map(accounts.map((a) => [a.id, a]));
        for (const r of tb.data?.rows ?? []) {
            const a = byId.get(r.account_id);
            if (a) m.set(a.id, a.normal_balance === 'debit' ? cents(r.closing_debit) - cents(r.closing_credit) : cents(r.closing_credit) - cents(r.closing_debit));
        }
        return m;
    }, [accounts, tb.data]);
    const visible = useMemo(() => (showInactive ? accounts : accounts.filter((a) => a.is_active)), [accounts, showInactive]);
    const tree = useMemo(() => build(visible, balances), [visible, balances]);
    const roleOf = useMemo(() => {
        const m = new Map<string, string[]>();
        for (const r of roles.data?.data ?? []) if (r.account) m.set(r.account.id, [...(m.get(r.account.id) ?? []), r.role]);
        return m;
    }, [roles.data]);

    const query = q.trim().toLowerCase();
    const expanded = open ?? new Set(accounts.filter((a) => a.is_group && (a.parent_id === null || accounts.find((p) => p.id === a.parent_id)?.parent_id === null)).map((a) => a.id));
    const toggle = (id: string): void => {
        const next = new Set(expanded);
        if (next.has(id)) next.delete(id);
        else next.add(id);
        setOpen(next);
    };

    const rows: Array<{ n: Node; depth: number }> = [];
    const walk = (nodes: Node[], depth: number): void => {
        for (const n of nodes) {
            if (query && !matches(n, query)) continue;
            rows.push({ n, depth });
            if (n.children.length && (query ? true : expanded.has(n.account.id))) walk(n.children, depth + 1);
        }
    };
    walk(tree, 0);

    const reloadAll = (): void => {
        list.reload();
        roles.reload();
        tb.reload();
    };

    return (
        <BooksPage
            title={t('acc.nav.accounts')}
            crumbs={[{ label: t('acc.nav.accounts') }]}
            actions={can.chart_manage ? <Button variant="primary" icon={<Plus className="size-4" aria-hidden />} onClick={() => setAdding('root')} data-testid="add-account">{t('acc.chart.add')}</Button> : null}
        >
            <div className="no-print mb-3 flex flex-wrap items-center gap-2">
                <Tabs items={[{ key: 'chart', label: t('acc.chart.tabChart') }, { key: 'roles', label: t('acc.chart.tabRoles') }]} value={tab} onChange={setTab} />
                {tab === 'chart' ? (
                    <>
                        <label className="relative min-w-0 flex-1 basis-56 sm:max-w-sm">
                            <span className="sr-only">{t('acc.chart.search')}</span>
                            <Search className="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-ink-3" aria-hidden />
                            <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder={t('acc.chart.search')} className="h-9 w-full rounded-[10px] bg-surface ps-9 pe-3 text-sm text-ink shadow-sm placeholder:text-ink-3 focus:shadow-[0_0_0_1px_var(--accent),var(--ring)]" />
                        </label>
                        <div className="ms-auto flex items-center gap-2 text-[13px] text-ink-2">
                            <Switch checked={showInactive} onChange={setShowInactive} label={t('acc.chart.showInactive')} /> {t('acc.chart.showInactive')}
                            <IconButton className="bg-surface text-ink shadow-sm" label={t('acc.chart.expandAll')} icon={<ChevronsUpDown className="size-4" aria-hidden />} onClick={() => setOpen(new Set(accounts.filter((a) => a.is_group).map((a) => a.id)))} />
                            <IconButton className="bg-surface text-ink shadow-sm" label={t('acc.chart.collapseAll')} icon={<ChevronsDownUp className="size-4" aria-hidden />} onClick={() => setOpen(new Set())} />
                        </div>
                    </>
                ) : null}
            </div>

            {list.error ? <ErrorBox error={list.error} onRetry={list.reload} /> : !list.data ? <Card><SkeletonBlock rows={10} /></Card> : tab === 'chart' ? (
                <Card>
                    {rows.length === 0 ? (
                        <EmptyState icon={ListTree} title={t('acc.chart.emptyTitle')} description={query ? t('acc.chart.emptySearch') : t('acc.chart.emptyHint')} />
                    ) : (
                        <div className="relative overflow-x-auto">
                            <table className="w-full min-w-[640px] text-[14px]" data-testid="chart-table">
                                <caption className="sr-only">{t('acc.nav.accounts')}</caption>
                                <thead>
                                    <tr className="border-b border-line text-xs tracking-wide text-ink-3">
                                        <th scope="col" className="px-5 py-2.5 text-start font-medium">{t('acc.col.account')}</th>
                                        <th scope="col" className="px-3 py-2.5 text-start font-medium max-lg:hidden">{t('acc.col.type')}</th>
                                        <th scope="col" className="px-3 py-2.5 text-start font-medium max-xl:hidden">{t('acc.chart.roles')}</th>
                                        <th scope="col" className="px-3 py-2.5 text-end font-medium">{t('acc.col.balance')}</th>
                                        <th scope="col" className="px-5 py-2.5 text-end font-medium"><span className="sr-only">{t('acc.col.actions')}</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map(({ n, depth }) => {
                                        const a = n.account;
                                        const isOpen = query ? true : expanded.has(a.id);
                                        return (
                                            <tr key={a.id} className={`border-b border-line last:border-0 ${a.is_group ? 'bg-[var(--hover)] font-semibold' : ''} ${a.is_active ? '' : 'text-ink-3'}`} data-account={a.code}>
                                                <td className="w-full max-w-0 px-5 py-2" style={{ paddingInlineStart: `${20 + depth * 22}px` }}>
                                                    <div className="flex min-w-0 items-center gap-2">
                                                        {n.children.length ? (
                                                            <button type="button" onClick={() => toggle(a.id)} aria-expanded={isOpen} aria-label={t(isOpen ? 'acc.chart.collapse' : 'acc.chart.expand', { name: a.name })} className="grid size-6 shrink-0 place-items-center rounded-md hover:bg-active">
                                                                {isOpen ? <ChevronDown className="size-4" aria-hidden /> : <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />}
                                                            </button>
                                                        ) : <span className="size-6 shrink-0" aria-hidden />}
                                                        <bdi dir="ltr" className="font-mono text-[13px] text-ink-3">{a.code}</bdi>
                                                        {a.is_group || !can.reports ? <span className="min-w-0 truncate">{accountName(a)}</span> : <Link href={`/books/ledger?account=${a.id}`} className="min-w-0 truncate hover:text-accent hover:underline">{accountName(a)}</Link>}
                                                        {!a.is_active ? <Badge>{t('acc.status.inactive')}</Badge> : null}
                                                        {a.is_contra ? <Badge>{t('acc.chart.contra')}</Badge> : null}
                                                    </div>
                                                </td>
                                                <td className="px-3 py-2 max-lg:hidden">{a.type && depth === 0 ? <Badge tone={TYPE_TONE[a.type] ?? 'neutral'}>{t(`acc.type.${a.type}` as MessageKey)}</Badge> : null}</td>
                                                <td className="px-3 py-2 max-xl:hidden">
                                                    <div className="flex flex-wrap gap-1">{(roleOf.get(a.id) ?? []).slice(0, 3).map((r) => <Badge key={r} tone="accent">{roleLabel(r, t)}</Badge>)}</div>
                                                </td>
                                                <td className="px-3 py-2 text-end">{can.reports && tb.data ? <Amount value={fromCents(n.total)} brackets /> : null}</td>
                                                <td className="px-5 py-1 text-end">
                                                    <RowActions
                                                        label={t('acc.chart.menu', { name: a.name })}
                                                        actions={[
                                                            { key: 'statement', label: t('acc.chart.statement'), icon: <ScrollText className="size-4 text-ink-3" aria-hidden />, href: `/books/ledger?account=${a.id}`, hidden: a.is_group || !can.reports },
                                                            { key: 'child', label: t('acc.chart.add'), icon: <Plus className="size-4 text-ink-3" aria-hidden />, onClick: () => setAdding(a), hidden: !a.is_group || !can.chart_manage },
                                                            { key: 'edit', label: t('acc.chart.editTitle'), icon: <Pencil className="size-4 text-ink-3" aria-hidden />, onClick: () => setEdit(a), hidden: !can.chart_manage },
                                                        ]}
                                                    />
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Card>
            ) : (
                <RolesTable roles={roles.data?.data ?? []} loading={roles.loading} error={roles.error} onRetry={roles.reload} canManage={can.chart_manage} onChanged={reloadAll} />
            )}

            {adding ? <AccountSheet parent={adding === 'root' ? null : adding} accounts={accounts} onClose={() => setAdding(null)} onSaved={() => { setAdding(null); reloadAll(); }} /> : null}
            {edit ? <EditSheet account={edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); reloadAll(); }} /> : null}
        </BooksPage>
    );
}

export function roleLabel(role: string, t: (k: MessageKey) => string): string {
    const key = `acc.role.${role}`;
    return key in en ? t(key as MessageKey) : role.replace(/_/g, ' ');
}

function RolesTable({ roles, loading, error, onRetry, canManage, onChanged }: { roles: Role[]; loading: boolean; error: HttpError | null; onRetry: () => void; canManage: boolean; onChanged: () => void }) {
    const { t } = useI18n();
    const branches = useBranches();
    const [map, setMap] = useState<Role | null>(null);
    if (error) return <ErrorBox error={error} onRetry={onRetry} />;
    if (loading && !roles.length) return <Card><SkeletonBlock rows={8} /></Card>;
    return (
        <Card>
            <p className="border-b border-line px-5 py-3 text-[13px] text-ink-3">{t('acc.roles.intro')}</p>
            <div className="relative overflow-x-auto">
                <table className="w-full min-w-[560px] text-[14px]" data-testid="roles-table">
                    <caption className="sr-only">{t('acc.chart.tabRoles')}</caption>
                    <thead>
                        <tr className="border-b border-line text-xs tracking-wide text-ink-3">
                            <th scope="col" className="px-5 py-2.5 text-start font-medium">{t('acc.roles.role')}</th>
                            <th scope="col" className="px-3 py-2.5 text-start font-medium">{t('acc.roles.account')}</th>
                            <th scope="col" className="px-3 py-2.5 text-start font-medium max-md:hidden">{t('acc.roles.scope')}</th>
                            <th scope="col" className="px-5 py-2.5 text-end font-medium"><span className="sr-only">{t('acc.col.actions')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {roles.map((r) => (
                            <tr key={r.id} className="border-b border-line last:border-0">
                                <td className="px-5 py-2"><span className="font-medium text-ink">{roleLabel(r.role, t)}</span> <bdi dir="ltr" className="ms-1 font-mono text-[12px] text-ink-3">{r.role}</bdi></td>
                                <td className="px-3 py-2">{r.account ? <><bdi dir="ltr" className="font-mono text-[13px] text-ink-3">{r.account.code}</bdi> {r.account.name}</> : '-'}</td>
                                <td className="px-3 py-2 text-ink-3 max-md:hidden">{r.branch_id ? branches.find((b) => b.id === r.branch_id)?.name ?? t('acc.roles.branchOnly') : t('acc.roles.company')}</td>
                                <td className="px-5 py-2 text-end">{canManage ? <Button size="sm" variant="ghost" onClick={() => setMap(r)} aria-label={t('acc.roles.remapFor', { name: roleLabel(r.role, t) })}>{t('acc.roles.remap')}</Button> : null}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {map ? <RoleSheet role={map} onClose={() => setMap(null)} onSaved={() => { setMap(null); onChanged(); }} /> : null}
        </Card>
    );
}

function RoleSheet({ role, onClose, onSaved }: { role: Role; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [acc, setAcc] = useState<AsyncOption | null>(role.account ? { value: role.account.id, label: `${role.account.code}  ${role.account.name}` } : null);
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const loader = useMemo(() => accountLoader(), []);
    const save = (): void => {
        if (!acc) return setErr(t('acc.roles.pick'));
        setBusy(true);
        setErr(null);
        api.put(`${ACC}/roles`, { role: role.role, account_id: acc.value, branch_id: role.branch_id, department_id: role.department_id })
            .then(() => { toast.success(t('acc.roles.saved')); onSaved(); })
            .catch((e: unknown) => setErr(e instanceof Error ? e.message : t('common.error')))
            .finally(() => setBusy(false));
    };
    return (
        <Sheet open onClose={onClose} title={t('acc.roles.remapTitle', { name: roleLabel(role.role, t) })} description={t('acc.roles.remapHint')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={busy} onClick={save}>{t('common.save')}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={err} />
                <AsyncSelect label={t('acc.roles.account')} value={acc} onChange={setAcc} loader={loader} minChars={1} required />
            </div>
        </Sheet>
    );
}

function AccountSheet({ parent, accounts, onClose, onSaved }: { parent: Account | null; accounts: Account[]; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const branches = useBranches();
    const groups = accounts.filter((a) => a.is_group && a.is_active);
    const f = useApiForm({ parent_id: parent?.id ?? '', code: '', name: '', name_ur: '', section: '', cash_flow: '', is_group: false, is_contra: false, branch_id: '', description: '' });
    const save = (): void => {
        const body = Object.fromEntries(Object.entries(f.data).filter(([, v]) => v !== '' && v !== false));
        f.submit<unknown>('POST', `${ACC}/accounts`, { ...body, parent_id: f.data.parent_id })
            .then(() => { toast.success(t('acc.chart.created')); onSaved(); })
            .catch(() => undefined);
    };
    return (
        <Sheet open onClose={onClose} title={t('acc.chart.addTitle')} description={t('acc.chart.addHint')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={f.processing} type="submit" form="account-form">{t('common.save')}</Button></>}>
            <form id="account-form" noValidate onSubmit={(e) => { e.preventDefault(); save(); }} className="flex flex-col gap-4">
                <FormAlert message={f.formError} />
                <Select label={t('acc.chart.parent')} required value={f.data.parent_id} error={f.errors.parent_id} onChange={(e) => f.set('parent_id', e.target.value)} options={[{ value: '', label: t('acc.chart.pickParent') }, ...groups.map((g) => ({ value: g.id, label: `${g.code}  ${g.name}` }))]} />
                <div className="grid grid-cols-2 gap-4">
                    <Input label={t('acc.col.code')} required value={f.data.code} error={f.errors.code} onChange={(e) => f.set('code', e.target.value)} dir="ltr" placeholder="1190" />
                    <Select label={t('acc.chart.kind')} value={f.data.is_group ? 'group' : 'account'} onChange={(e) => f.set('is_group', e.target.value === 'group')} options={[{ value: 'account', label: t('acc.chart.postingAccount') }, { value: 'group', label: t('acc.chart.groupAccount') }]} />
                </div>
                <Input label={t('acc.chart.nameEn')} required value={f.data.name} error={f.errors.name} onChange={(e) => f.set('name', e.target.value)} />
                <Input label={t('acc.chart.nameUr')} value={f.data.name_ur} error={f.errors.name_ur} onChange={(e) => f.set('name_ur', e.target.value)} dir="rtl" />
                <Select label={t('acc.chart.section')} hint={t('acc.chart.sectionHint')} value={f.data.section} onChange={(e) => f.set('section', e.target.value)} options={[{ value: '', label: t('acc.chart.inherit') }, ...SECTIONS.map((s) => ({ value: s, label: t(`acc.section.${s}` as MessageKey) }))]} />
                <Select label={t('acc.chart.cashFlow')} hint={t('acc.chart.cashFlowHint')} value={f.data.cash_flow} onChange={(e) => f.set('cash_flow', e.target.value)} options={[{ value: '', label: t('acc.chart.inherit') }, ...CASH_FLOWS.map((s) => ({ value: s, label: t(`acc.cf.class.${s}` as MessageKey) }))]} />
                <Select label={t('acc.col.branch')} hint={t('acc.chart.branchHint')} value={f.data.branch_id} onChange={(e) => f.set('branch_id', e.target.value)} options={[{ value: '', label: t('acc.chart.allBranches') }, ...branches.map((b) => ({ value: b.id, label: b.name }))]} />
                <Checkbox label={t('acc.chart.isContra')} hint={t('acc.chart.contraHint')} checked={f.data.is_contra} onChange={(e) => f.set('is_contra', e.target.checked)} />
                <Textarea label={t('acc.col.description')} value={f.data.description} onChange={(e) => f.set('description', e.target.value)} />
            </form>
        </Sheet>
    );
}

function EditSheet({ account, onClose, onSaved }: { account: Account; onClose: () => void; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const confirm = useConfirm();
    const f = useApiForm({ name: account.name, name_ur: account.name_ur ?? '', description: '' });
    const patch = (body: Record<string, unknown>, okMsg: string): void => {
        f.submit<unknown>('PATCH', `${ACC}/accounts/${account.id}`, body).then(() => { toast.success(okMsg); onSaved(); }).catch(() => undefined);
    };
    const toggleActive = async (): Promise<void> => {
        if (account.is_active) {
            const r = await confirm({ title: t('acc.chart.deactivateTitle', { name: account.name }), description: t('acc.chart.deactivateHint'), danger: true, confirmLabel: t('acc.chart.deactivate') });
            if (!r.confirmed) return;
        }
        patch({ is_active: !account.is_active }, account.is_active ? t('acc.chart.deactivated') : t('acc.chart.activated'));
    };
    return (
        <Sheet open onClose={onClose} title={t('acc.chart.editTitle')} description={`${account.code}  ${account.name}`}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" loading={f.processing} type="submit" form="edit-account-form">{t('common.save')}</Button></>}>
            <form id="edit-account-form" noValidate onSubmit={(e) => { e.preventDefault(); patch({ name: f.data.name, name_ur: f.data.name_ur || null }, t('acc.chart.saved')); }} className="flex flex-col gap-4">
                <FormAlert message={f.formError} />
                <Input label={t('acc.chart.nameEn')} required value={f.data.name} error={f.errors.name} onChange={(e) => f.set('name', e.target.value)} />
                <Input label={t('acc.chart.nameUr')} value={f.data.name_ur} error={f.errors.name_ur} onChange={(e) => f.set('name_ur', e.target.value)} dir="rtl" />
                <dl className="grid grid-cols-2 gap-3 rounded-xl bg-[var(--hover)] p-4 text-[13px]">
                    <div><dt className="text-ink-3">{t('acc.col.code')}</dt><dd className="font-mono text-ink"><bdi dir="ltr">{account.code}</bdi></dd></div>
                    <div><dt className="text-ink-3">{t('acc.col.type')}</dt><dd className="text-ink">{account.type ? t(`acc.type.${account.type}` as MessageKey) : ''}</dd></div>
                    <div><dt className="text-ink-3">{t('acc.chart.section')}</dt><dd className="text-ink">{account.section ? t(`acc.section.${account.section}` as MessageKey) : '-'}</dd></div>
                    <div><dt className="text-ink-3">{t('acc.chart.normal')}</dt><dd className="text-ink">{t(account.normal_balance === 'debit' ? 'acc.col.debit' : 'acc.col.credit')}</dd></div>
                </dl>
                <div className="flex items-center justify-between gap-3 rounded-xl border border-line p-4">
                    <div><p className="text-[14px] font-medium text-ink">{account.is_active ? t('acc.status.active') : t('acc.status.inactive')}</p><p className="text-[13px] text-ink-3">{t('acc.chart.activeHint')}</p></div>
                    <Button variant={account.is_active ? 'danger' : 'secondary'} onClick={() => void toggleActive()}>{account.is_active ? t('acc.chart.deactivate') : t('acc.chart.activate')}</Button>
                </div>
            </form>
        </Sheet>
    );
}
