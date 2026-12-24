import { SubNav } from '@/components/admin/kit';
import { useI18n } from '@/lib/i18n';

export function CatalogNav() {
    const { t } = useI18n();
    return (
        <SubNav
            label={t('ad.cat.nav')}
            items={[
                { href: '/catalog', label: t('ad.cat.tests'), perm: 'tests.view', match: '/catalog/tests' },
                { href: '/catalog/packages', label: t('ad.cat.packages'), perm: 'packages.view' },
                { href: '/catalog/price-lists', label: t('ad.cat.priceLists'), perm: 'price_lists.view' },
                { href: '/catalog/narrative-templates', label: t('ad.cat.narrative'), perm: 'narrative_templates.view' },
                { href: '/catalog/workflow', label: t('ad.cat.workflow'), perm: 'workflow.manage' },
                { href: '/catalog/review', label: t('ad.cat.review'), perm: 'tests.view', more: true },
                { href: '/catalog/missing-prices', label: t('qa.mp.nav'), perm: 'price_lists.manage', more: true },
                { href: '/catalog/ranges/import', label: t('rng.nav'), perm: 'catalog.ranges_import', more: true },
            ]}
        />
    );
}
