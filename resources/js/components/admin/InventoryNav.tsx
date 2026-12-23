import { SubNav } from '@/components/admin/kit';
import { useI18n } from '@/lib/i18n';

export function InventoryNav() {
    const { t } = useI18n();
    return (
        <SubNav
            label={t('ad.inv.nav')}
            items={[
                { href: '/inventory', label: t('ad.inv.stock'), perm: 'stock.view' },
                { href: '/inventory?view=items', label: t('ad.m.items'), perm: 'items.view' },
                { href: '/inventory/batches', label: t('ad.inv.batches'), perm: 'stock.view' },
                { href: '/inventory/movements', label: t('ad.inv.movements'), perm: 'stock.view' },
                { href: '/inventory/purchase-orders', label: t('ad.inv.po'), perm: 'purchase_orders.view' },
                { href: '/inventory/suppliers', label: t('nav.i.suppliers'), perm: 'suppliers.view' },
            ]}
        />
    );
}
