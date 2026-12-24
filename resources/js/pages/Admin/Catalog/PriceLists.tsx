import { useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Copy, FileUp, ListChecks } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import SettingsLayout from '@/layouts/SettingsLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { FormAlert, sanitizeDecimal } from '@/components/form';
import { Button, Input, Select, Sheet, Tabs, controlClass, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { MasterList, type Row } from '@/components/admin/MasterList';
import { StickyBar, ToggleRow, useUnsavedGuard } from '@/components/admin/kit';
import { A, trimNumber, useLookup, type Envelope } from '@/lib/admin/api';
import { masterSpec } from '@/lib/admin/masters';
import { api, HttpError } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import { useMoney } from '@/lib/counter';
import { cn } from '@/lib/cn';

interface Item { id: string; code: string; name: string; base_price: string; list_price: string | null }

const PATH = '/catalog/price-lists';

/** Price lists; `?list=<id>` opens the prices of one list, so Back and links work. */
export default function PriceLists() {
    const { t } = useI18n();
    const { url } = usePage();
    const open = new URLSearchParams(url.split('?')[1] ?? '').get('list');
    const spec = useMemo(() => masterSpec('price-lists', t)!, [t]);
    if (open) return <PriceGrid key={open} listId={open} />;
    const prices = (r: Row) => `${PATH}?list=${r.id}`;
    return (
        <MasterList
            spec={spec}
            onOpen={(r) => router.visit(prices(r))}
            rowActions={(r) => [{ key: 'prices', label: t('ad.pl.prices'), icon: <ListChecks className="size-4 text-ink-3" aria-hidden />, href: prices(r) }]}
            page={({ action, list }) => (
                <SettingsLayout wide title={t('ad.settings.i.price_lists')} actions={action}>
                    <CatalogNav />
                    {list}
                </SettingsLayout>
            )}
        />
    );
}

function PriceGrid({ listId }: { listId: string }) {
    const { t } = useI18n();
    const toast = useToast();
    const { can } = usePermission();
    const money = useMoney();
    const canEdit = can('price_lists.manage');
    const lists = useLookup('price-lists');
    const name = lists.rows.find((l) => l.id === listId)?.name ?? '';
    const [type, setType] = useState<'test' | 'package'>('test');
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const endpoint = `${A}/catalog/price-lists/${listId}/items${type === 'package' ? '?type=package' : ''}`;
    const fl = useFetchList<Item>(endpoint, { defaults, syncUrl: false });
    const departments = useLookup('departments');
    const [pending, setPending] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [tool, setTool] = useState<'copy' | 'import' | null>(null);
    const n = Object.keys(pending).length;
    useUnsavedGuard(n > 0);

    const save = async () => {
        setBusy(true);
        try {
            await api.put(`${A}/catalog/price-lists/${listId}/items`, { items: Object.entries(pending).map(([id, price]) => ({ [type === 'test' ? 'test_id' : 'package_id']: id, price: price === '' ? null : Number(price) })) });
            toast.success(t('ad.pl.saved', { n }));
            setPending({});
            fl.reload();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    const filters: FilterDef[] = [
        ...(type === 'test' ? [{ key: 'department_id', type: 'select', label: t('ad.f.department'), options: departments.rows.map((d) => ({ value: d.id, label: d.name })) } as FilterDef] : []),
        { key: 'priced', type: 'select', label: t('ad.pl.priced'), options: [{ value: '1', label: t('ad.pl.pricedYes') }, { value: '0', label: t('ad.pl.pricedNo') }] },
    ];
    const columns: DataListColumn<Item>[] = [
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso font-medium">{r.code}</span>, value: (r) => r.code },
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => <bdi>{r.name}</bdi>, value: (r) => r.name },
        { key: 'base', header: t('ad.pl.base'), align: 'end', show: 'lg', cell: (r) => money(r.base_price), value: (r) => trimNumber(r.base_price) },
        {
            key: 'price', header: t('ad.pl.listPrice'), sortKey: 'list_price', align: 'end', required: true,
            cell: (r) => (canEdit ? <input type="text" inputMode="decimal" dir="ltr" autoComplete="off" aria-label={t('ad.pl.listPriceFor', { name: r.name })} placeholder={trimNumber(r.base_price)} value={r.id in pending ? pending[r.id]! : r.list_price === null ? '' : String(Number(r.list_price))} onChange={(e) => { const v = sanitizeDecimal(e.target.value); setPending((p) => ({ ...p, [r.id]: v })); }} className={cn(controlClass, 'ms-auto !h-8 !w-32 text-end tabular-nums')} /> : r.list_price === null ? t('ad.pl.usesBase') : money(r.list_price)),
            value: (r) => (r.list_price === null ? '' : trimNumber(r.list_price)),
        },
    ];
    return (
        <AppLayout
            title={name ? t('ad.pl.pricesOf', { name }) : t('ad.pl.prices')}
            crumbs={[{ label: t('ad.settings.i.price_lists'), href: PATH }, { label: name || t('ad.pl.prices') }]}
            actions={canEdit ? (
                <>
                    <Button icon={<Copy className="size-4" aria-hidden />} onClick={() => setTool('copy')}>{t('ad.pl.copy')}</Button>
                    <Button icon={<FileUp className="size-4" aria-hidden />} onClick={() => setTool('import')} data-testid="pl-import">{t('ad.pl.import')}</Button>
                </>
            ) : undefined}
        >
            <div className="mb-4"><Tabs items={[{ key: 'test', label: t('ad.cat.tests') }, { key: 'package', label: t('ad.cat.packages') }]} value={type} onChange={(k) => { setType(k); setPending({}); }} /></div>
            <DataList<Item> id={`pl-${type}`} title={`${name}: ${type === 'test' ? t('ad.cat.tests') : t('ad.cat.packages')}`} list={fl} rows={fl.rows} meta={fl.meta} error={fl.error?.message ?? null} rowKey={(r) => r.id} filters={filters} quickKey="priced" columns={columns} searchKey="search" noServerPdf />
            {n > 0 ? (
                <StickyBar note={<span role="status">{t('ad.pl.pending', { n })}</span>}>
                    <Button onClick={() => setPending({})}>{t('ad.discard')}</Button>
                    <Button variant="primary" loading={busy} onClick={() => void save()} data-testid="pl-save">{t('ad.pl.saveN', { n })}</Button>
                </StickyBar>
            ) : null}
            {tool === 'copy' ? <CopyDialog listId={listId} onClose={() => setTool(null)} onDone={() => { setTool(null); fl.reload(); }} /> : null}
            {tool === 'import' ? <ImportDialog listId={listId} onClose={() => setTool(null)} onDone={() => { setTool(null); fl.reload(); }} /> : null}
        </AppLayout>
    );
}

function CopyDialog({ listId, onClose, onDone }: { listId: string; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const lists = useLookup('price-lists');
    const [from, setFrom] = useState('');
    const [percent, setPercent] = useState('0');
    const [overwrite, setOverwrite] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const go = async () => {
        try {
            const r = await api.post<Envelope<{ copied: number }>>(`${A}/catalog/price-lists/${listId}/copy`, { from_list_id: from, percent: Number(percent) || 0, overwrite });
            toast.success(r.message);
            onDone();
        } catch (e) {
            setError(e instanceof HttpError ? (Object.values(e.firstErrors)[0] ?? e.message) : t('common.error'));
        }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.pl.copy')} description={t('ad.pl.copyHint')} footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button variant="primary" disabled={!from} onClick={() => void go()}>{t('ad.pl.copyGo')}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={error} />
                <Select label={t('ad.pl.copyFrom')} value={from} onChange={(e) => setFrom(e.target.value)} options={[{ value: '', label: t('ad.choose') }, ...lists.rows.filter((l) => l.id !== listId).map((l) => ({ value: l.id, label: l.name }))]} />
                <Input label={t('ad.pl.percent')} type="number" step="any" value={percent} onChange={(e) => setPercent(e.target.value)} hint={t('ad.pl.percentHint')} />
                <ToggleRow label={t('ad.pl.overwrite')} hint={t('ad.pl.overwriteHint')} checked={overwrite} onChange={setOverwrite} />
            </div>
        </Sheet>
    );
}

interface ImportResult { rows: number; dry_run: boolean; warnings: string[]; inserted: number; updated: number; unchanged: number; base_prices_set: number; unknown: string[] }

function ImportDialog({ listId, onClose, onDone }: { listId: string; onClose: () => void; onDone: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const file = useRef<HTMLInputElement>(null);
    const [name, setName] = useState('');
    const [setBase, setSetBase] = useState(false);
    const [result, setResult] = useState<ImportResult | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const run = async (dry: boolean) => {
        const f = file.current?.files?.[0];
        if (!f) return;
        setBusy(true);
        setError(null);
        const fd = new FormData();
        fd.append('file', f);
        fd.append('dry_run', dry ? '1' : '0');
        fd.append('set_base', setBase ? '1' : '0');
        try {
            const r = await api.post<Envelope<ImportResult>>(`${A}/catalog/price-lists/${listId}/import`, fd);
            setResult(r.data);
            if (!dry) {
                toast.success(t('ad.pl.imported'));
                onDone();
            }
        } catch (e) {
            setResult(null);
            setError(e instanceof HttpError ? (e.firstErrors.file ?? e.message) : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <Sheet open onClose={onClose} title={t('ad.pl.import')} description={t('ad.pl.importHint')}
            footer={<><Button onClick={onClose}>{t('common.cancel')}</Button><Button disabled={!name} loading={busy} onClick={() => void run(true)} data-testid="import-check">{t('ad.pl.check')}</Button><Button variant="primary" disabled={!result || result.dry_run === false} loading={busy} onClick={() => void run(false)} data-testid="import-apply">{t('ad.pl.apply')}</Button></>}>
            <div className="flex flex-col gap-4">
                <FormAlert message={error} />
                <label className="flex flex-col gap-1.5 text-[13px] font-medium text-ink-2">
                    {t('ad.pl.csv')}
                    <input ref={file} type="file" accept=".csv,text/csv,text/plain" data-testid="import-file" onChange={(e) => { setName(e.target.files?.[0]?.name ?? ''); setResult(null); }} className="block w-full rounded-[10px] bg-surface p-2 text-sm text-ink shadow-[0_0_0_1px_var(--border-strong)] file:me-3 file:rounded-lg file:border-0 file:bg-active file:px-3 file:py-1.5 file:text-sm" />
                </label>
                <p className="text-[13px] text-ink-3">{t('ad.pl.csvFormat')}</p>
                <ToggleRow label={t('ad.pl.setBase')} hint={t('ad.pl.setBaseHint')} checked={setBase} onChange={(v) => { setSetBase(v); setResult(null); }} />
                {result ? (
                    <div className="rounded-xl bg-surface-2 p-4 text-[14px]" role="status" data-testid="import-result">
                        <p className="font-semibold">{result.dry_run ? t('ad.pl.dryTitle') : t('ad.pl.doneTitle')}</p>
                        <ul className="mt-2 grid grid-cols-2 gap-1 text-ink-2">
                            <li>{t('ad.pl.rows', { n: result.rows })}</li><li>{t('ad.pl.inserted', { n: result.inserted })}</li><li>{t('ad.pl.updated', { n: result.updated })}</li><li>{t('ad.pl.unchanged', { n: result.unchanged })}</li>
                        </ul>
                        {result.unknown.length ? <p className="mt-2 text-warning">{t('ad.pl.unknown', { n: result.unknown.length })}: <span className="ltr-iso">{result.unknown.slice(0, 20).join(', ')}</span></p> : null}
                        {result.warnings.length ? <ul className="mt-2 list-disc ps-5 text-[13px] text-ink-3">{result.warnings.slice(0, 8).map((w) => <li key={w}>{w}</li>)}</ul> : null}
                    </div>
                ) : null}
            </div>
        </Sheet>
    );
}
