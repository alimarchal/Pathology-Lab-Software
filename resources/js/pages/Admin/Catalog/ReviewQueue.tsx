import { useMemo } from 'react';
import { Link } from '@inertiajs/react';
import { BadgeCheck } from 'lucide-react';
import AppLayout from '@/layouts/AppLayout';
import { DataList, useFetchList, type DataListColumn, type FilterDef } from '@/components/datalist';
import { useConfirm } from '@/components/form';
import { Badge, Button, useToast } from '@/components/ui';
import { CatalogNav } from '@/components/admin/CatalogNav';
import { A, useLookup } from '@/lib/admin/api';
import { ageText, rangeText } from '@/lib/admin/format';
import { api } from '@/lib/http';
import { useI18n, type MessageKey } from '@/lib/i18n';
import { usePermission } from '@/lib/permissions';
import type { RangeRow } from '@/types/admin';

interface Row extends RangeRow { id: string; test_id: string; test_name: string; test_code: string; parameter_name: string; parameter_code: string }

/** Ranges that came from the standard seed (or were edited by staff) and still need a pathologist's sign-off. */
export default function ReviewQueue() {
    const { t } = useI18n();
    const { can } = usePermission();
    const toast = useToast();
    const confirm = useConfirm();
    const defaults = useMemo(() => ({ sort: 'test_name' }), []);
    const list = useFetchList<Row>(`${A}/catalog/review-queue`, { defaults });
    const departments = useLookup('departments');
    const canSign = can('results.approve');

    const sign = async (ids: string[]) => {
        try {
            await api.post(`${A}/catalog/review-queue/sign-off`, { ids });
            toast.success(t('ad.review.done', { n: ids.length }));
            list.reload();
        } catch (e) {
            toast.error(e instanceof Error ? e.message : t('common.error'));
        }
    };
    const signPage = async () => {
        const c = await confirm({ title: t('ad.review.signPageTitle', { n: list.rows.length }), description: t('ad.review.signPageBody'), confirmLabel: t('ad.review.signPage') });
        if (c.confirmed) await sign(list.rows.map((r) => r.id));
    };
    const filters: FilterDef[] = [
        { key: 'department_id', type: 'select', label: t('ad.f.department'), options: departments.rows.map((d) => ({ value: d.id, label: d.name })) },
        { key: 'critical_only', type: 'boolean', label: t('ad.review.criticalOnly') },
    ];
    const columns: DataListColumn<Row>[] = [
        { key: 'test', header: t('ad.cat.test'), sortKey: 'test_name', required: true, card: 'title', cell: (r) => <Link className="font-medium text-accent hover:underline" href={`/catalog/tests/${r.test_id}`}>{r.test_name}</Link>, value: (r) => r.test_name },
        { key: 'param', header: t('ad.param.one'), sortKey: 'parameter_name', card: 'subtitle', cell: (r) => r.parameter_name, value: (r) => r.parameter_name },
        { key: 'sex', header: t('ad.range.sex'), show: 'lg', cell: (r) => t(`ad.sex.${r.sex}` as MessageKey), value: (r) => r.sex },
        { key: 'age', header: t('ad.range.age'), cell: (r) => ageText(r.age_min_days, r.age_max_days), value: (r) => ageText(r.age_min_days, r.age_max_days) },
        { key: 'range', header: t('ad.range.normal'), align: 'end', cell: (r) => <span className="tabular-nums">{rangeText(r)}</span>, value: (r) => rangeText(r) },
        { key: 'crit', header: t('ad.range.critical'), align: 'end', show: 'lg', cell: (r) => <span className="tabular-nums">{r.critical_low !== null || r.critical_high !== null ? `< ${r.critical_low ?? '–'} / > ${r.critical_high ?? '–'}` : ''}</span>, value: (r) => `${r.critical_low ?? ''}/${r.critical_high ?? ''}` },
        { key: 'sign', header: '', card: 'badge', cell: (r) => (canSign ? <Button size="sm" icon={<BadgeCheck className="size-4" aria-hidden />} onClick={() => void sign([r.id])}>{t('ad.range.sign')}</Button> : <Badge tone="warning">{t('ad.range.needsReview')}</Badge>), value: () => '' },
    ];
    return (
        <AppLayout title={t('ad.settings.i.review')} wide>
            <CatalogNav />
            <p className="mb-4 max-w-3xl text-[14px] text-ink-2">{t('ad.review.intro')}</p>
            <DataList<Row>
                id="catalog-review" title={t('ad.settings.i.review')} list={list} rows={list.rows} meta={list.meta} error={list.error?.message ?? null} rowKey={(r) => r.id} filters={filters} columns={columns}
                searchKey="search" emptyTitle={t('ad.review.empty')} emptyDescription={t('ad.review.emptyHint')}
                toolbar={canSign && list.rows.length > 0 ? <Button variant="primary" icon={<BadgeCheck className="size-4" aria-hidden />} onClick={() => void signPage()} data-testid="sign-page">{t('ad.review.signPage')}</Button> : null}
            />
        </AppLayout>
    );
}
