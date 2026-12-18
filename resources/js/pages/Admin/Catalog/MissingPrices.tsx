import { useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';
import { FileUp } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { sanitizeDecimal } from '@/components/form';
import { Badge, Button, controlClass, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { A, useLookup, type Envelope } from '@/lib/admin/api';
import { api, HttpError } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';

interface Row {
    id: string;
    code: string;
    name: string;
    kind: 'lab' | 'imaging' | 'narrative';
    department: string | null;
}

/** One row's price box: type the amount, Enter (or Save) stores it; the row then leaves the list. Nothing is ever pre-filled or guessed. */
function PriceCell({ row, onSaved }: { row: Row; onSaved: () => void }) {
    const { t } = useI18n();
    const toast = useToast();
    const [value, setValue] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const save = async () => {
        if (!(Number(value) > 0) || busy) {
            setError(t('qa.price.enterHint'));
            return;
        }
        setBusy(true);
        setError(undefined);
        try {
            await api.put<Envelope<unknown>>(`${A}/catalog/missing-prices/${row.id}`, { price: Number(value) });
            toast.success(t('qa.mp.saved', { code: row.code }));
            onSaved();
        } catch (e) {
            setError(e instanceof HttpError ? e.firstErrors.price ?? e.message : t('common.error'));
        } finally {
            setBusy(false);
        }
    };
    return (
        <form className="flex items-start justify-end gap-2" noValidate onSubmit={(e) => { e.preventDefault(); void save(); }}>
            <div className="w-36">
                <input
                    type="text" inputMode="decimal" dir="ltr" autoComplete="off" aria-label={t('qa.mp.priceFor', { code: row.code })} aria-invalid={error ? true : undefined} aria-describedby={error ? `mp-err-${row.id}` : undefined}
                    data-testid={`mp-price-${row.code}`} value={value} onChange={(e) => setValue(sanitizeDecimal(e.target.value))} className={controlClass}
                />
                {error ? <p id={`mp-err-${row.id}`} role="alert" className="mt-1 text-xs text-danger">{error}</p> : null}
            </div>
            <Button type="submit" size="sm" variant="primary" loading={busy} className="mt-0.5" data-testid={`mp-save-${row.code}`}>{t('qa.mp.set')}</Button>
        </form>
    );
}

export default function MissingPrices({ count }: { count: number }) {
    const { t } = useI18n();
    const defaults = useMemo(() => ({ sort: 'name' }), []);
    const list = useFetchList<Row>('/admin/api/catalog/missing-prices', { defaults });
    const departments = useLookup('departments');
    const filters: FilterDef[] = [
        { key: 'department_id', type: 'select', label: t('ad.f.department'), options: departments.rows.map((d) => ({ value: d.id, label: d.name })) },
        { key: 'kind', type: 'select', label: t('ad.f.testKind'), options: (['lab', 'imaging', 'narrative'] as const).map((k) => ({ value: k, label: t(`ad.tkind.${k}` as MessageKey) })) },
    ];
    const columns: DataListColumn<Row>[] = [
        { key: 'code', header: t('ad.f.code'), sortKey: 'code', required: true, card: 'subtitle', cell: (r) => <span className="ltr-iso font-medium">{r.code}</span>, value: (r) => r.code },
        { key: 'name', header: t('ad.f.name'), sortKey: 'name', required: true, card: 'title', cell: (r) => r.name, value: (r) => r.name },
        { key: 'department', header: t('ad.f.department'), show: 'lg', cell: (r) => r.department ?? '', value: (r) => r.department ?? '' },
        { key: 'kind', header: t('ad.f.testKind'), sortKey: 'kind', show: 'xl', cell: (r) => <Badge tone="neutral">{t(`ad.tkind.${r.kind}` as MessageKey)}</Badge>, value: (r) => r.kind },
        { key: 'price', header: t('qa.mp.price'), align: 'end', required: true, cell: (r) => <PriceCell row={r} onSaved={() => list.reload()} />, value: () => '' },
    ];
    return (
        <AppLayout title={t('qa.mp.title')} wide>
            <CatalogNav />
            <p className="mb-4 max-w-3xl text-[14px] text-ink-2">{t('qa.mp.intro')}</p>
            <DataList<Row>
                id="missing-prices" title={t('qa.mp.count', { n: list.meta?.total ?? count })} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="search" searchPlaceholder={t('qa.mp.search')} emptyTitle={t('qa.mp.empty')} emptyDescription={t('qa.mp.emptyHint')}
                toolbar={<Link href="/catalog/price-lists" className="inline-flex h-10 items-center gap-2 rounded-full bg-surface px-4 text-[14px] font-medium text-accent shadow-sm hover:bg-hover focus-visible:outline-2 focus-visible:outline-accent" data-testid="mp-import"><FileUp className="size-4" aria-hidden />{t('qa.mp.import')}</Link>}
            />
        </AppLayout>
    );
}
