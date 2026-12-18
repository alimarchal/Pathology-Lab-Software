import type { DataListColumn, FilterDef } from '@/components/datalist';
import { Badge } from '@/components/ui';
import type { FieldSpec } from '@/components/admin/kit';
import { activeBadge, type MasterSpec, type Row } from '@/components/admin/MasterList';
import { ReferrerRules } from '@/components/admin/ReferrerRules';
import { ReferrerPortalAccess } from '@/components/admin/ReferrerPortalAccess';
import { QcTargets } from '@/components/admin/QcTargets';
import { trimNumber } from '@/lib/admin/api';
import { t, type MessageKey } from '@/lib/i18n';

type Tr = typeof t;

const text = (v: unknown): string => (v === null || v === undefined ? '' : String(v));

/** Plain column from a row key. */
function col(key: string, header: string, o: Partial<DataListColumn<Row>> & { sort?: boolean | string; num?: boolean; mono?: boolean } = {}): DataListColumn<Row> {
    const { sort, num, mono, ...rest } = o;
    return {
        key,
        header,
        sortKey: sort === true ? key : typeof sort === 'string' ? sort : undefined,
        align: num ? 'end' : undefined,
        cell: (r) => <span className={mono ? 'ltr-iso font-medium' : num ? 'tabular-nums' : undefined}>{num ? trimNumber(r[key] as string) : text(r[key])}</span>,
        value: (r) => (num ? trimNumber(r[key] as string) : text(r[key])),
        ...rest,
    };
}

const statusCol = (tr: Tr): DataListColumn<Row> => ({ key: 'is_active', header: tr('ad.status'), card: 'badge', cell: (r) => activeBadge(tr, r.is_active), value: (r) => (r.is_active ? tr('ad.active') : tr('ad.inactive')) });
const activeFilter = (tr: Tr): FilterDef => ({ key: 'is_active', type: 'select', label: tr('ad.status'), options: [{ value: '1', label: tr('ad.active') }, { value: '0', label: tr('ad.inactive') }] });
const nameF = (tr: Tr): FilterDef => ({ key: 'name', type: 'text', label: tr('ad.f.name') });
const codeF = (tr: Tr): FilterDef => ({ key: 'code', type: 'text', label: tr('ad.f.code') });
const F = (key: string, label: string, type: FieldSpec['type'], o: Partial<FieldSpec> = {}): FieldSpec => ({ key, label, type, ...o });

export const MASTER_LABEL: Record<string, MessageKey> = {
    referrers: 'ad.m.referrers', 'collection-centres': 'ad.m.centres', 'corporate-clients': 'ad.m.corporate', 'rejection-reasons': 'ad.m.rejection', units: 'ad.m.units', 'sample-types': 'ad.m.sampleTypes',
    containers: 'ad.m.containers', methods: 'ad.m.methods', departments: 'ad.m.departments', categories: 'ad.m.categories', suppliers: 'ad.m.suppliers', items: 'ad.m.items', 'price-lists': 'ad.m.priceLists', 'qc-materials': 'ad.m.qcMaterials',
};

const perm = (g: string) => ({ create: `${g}.create`, update: `${g}.update`, delete: `${g}.delete` });
const masters = { create: 'masters.manage', update: 'masters.manage', delete: 'masters.manage' };

const KINDS = (tr: Tr) => ['doctor', 'hospital', 'clinic', 'agent'].map((k) => ({ value: k, label: tr(`ad.kind.${k}` as MessageKey) }));
const PL_KINDS = (tr: Tr) => ['walk_in', 'corporate', 'referrer', 'centre', 'insurance'].map((k) => ({ value: k, label: tr(`ad.plkind.${k}` as MessageKey) }));
const ITEM_CATS = (tr: Tr) => ['reagent', 'consumable', 'kit', 'calibrator', 'control', 'general'].map((k) => ({ value: k, label: tr(`ad.icat.${k}` as MessageKey) }));

export function masterSpec(slug: string, tr: Tr = t): MasterSpec | null {
    const code = (header = tr('ad.f.code')) => col('code', header, { sort: true, required: true, card: 'subtitle', mono: true });
    const name = () => col('name', tr('ad.f.name'), { sort: true, required: true, card: 'title' });
    const phone = () => col('phone', tr('ad.f.phone'), { show: 'lg', cell: (r) => <span className="ltr-iso">{text(r.phone)}</span> });
    switch (slug) {
        case 'referrers':
            return {
                slug, title: tr('ad.m.referrers'), noun: tr('ad.n.referrer'), defaultSort: 'name', perms: perm('referrers'),
                columns: [code(), name(), col('kind', tr('ad.f.kind'), { sort: true, cell: (r) => <Badge>{tr(`ad.kind.${text(r.kind)}` as MessageKey)}</Badge>, value: (r) => tr(`ad.kind.${text(r.kind)}` as MessageKey) }), col('specialization', tr('ad.f.specialization'), { show: 'lg' }), phone(), statusCol(tr)],
                filters: [{ key: 'kind', type: 'select', label: tr('ad.f.kind'), options: KINDS(tr) }, { key: 'specialization', type: 'text', label: tr('ad.f.specialization') }, codeF(tr), activeFilter(tr)],
                fields: [F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('kind', tr('ad.f.kind'), 'select', { required: true, options: KINDS(tr) }), F('phone', tr('ad.f.phone'), 'text'),
                    F('specialization', tr('ad.f.specialization'), 'text', { advanced: true }), F('qualification', tr('ad.f.qualification'), 'text', { advanced: true }), F('pmdc_no', tr('ad.f.pmdc'), 'text', { advanced: true }), F('email', tr('ad.f.email'), 'email', { advanced: true }),
                    F('address', tr('ad.f.address'), 'textarea', { advanced: true }), F('default_price_list_id', tr('ad.f.priceList'), 'lookup', { lookup: 'price-lists', advanced: true }), F('is_active', tr('ad.active'), 'switch')],
                extra: (row) => <><ReferrerRules referrerId={row.id} /><ReferrerPortalAccess referrerId={row.id} /></>,
            };
        case 'collection-centres':
            return {
                slug, title: tr('ad.m.centres'), noun: tr('ad.n.centre'), defaultSort: 'name', perms: perm('collection_centres'),
                columns: [code(), name(), col('city', tr('ad.f.city'), { sort: true, show: 'lg' }), col('contact_person', tr('ad.f.contact'), { show: 'xl' }), phone(), statusCol(tr)],
                filters: [{ key: 'city', type: 'text', label: tr('ad.f.city') }, codeF(tr), activeFilter(tr)],
                fields: [F('branch_id', tr('ad.f.branch'), 'lookup', { lookup: 'branches', required: true, createOnly: true }), F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }),
                    F('city', tr('ad.f.city'), 'text'), F('contact_person', tr('ad.f.contact'), 'text'), F('phone', tr('ad.f.phone'), 'text'), F('address', tr('ad.f.address'), 'textarea', { advanced: true }),
                    F('price_list_id', tr('ad.f.priceList'), 'lookup', { lookup: 'price-lists', advanced: true }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'corporate-clients':
            return {
                slug, title: tr('ad.m.corporate'), noun: tr('ad.n.corporate'), defaultSort: 'name', perms: perm('corporate_clients'),
                columns: [code(), name(), col('contact_person', tr('ad.f.contact'), { show: 'lg' }), col('credit_limit', tr('ad.f.creditLimit'), { num: true, sort: true, show: 'lg' }), col('payment_terms_days', tr('ad.f.terms'), { num: true, show: 'xl' }), statusCol(tr)],
                filters: [codeF(tr), activeFilter(tr)],
                fields: [F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('contact_person', tr('ad.f.contact'), 'text'), F('phone', tr('ad.f.phone'), 'text'),
                    F('credit_limit', tr('ad.f.creditLimit'), 'money'), F('payment_terms_days', tr('ad.f.terms'), 'number', { step: '1', hint: tr('ad.f.termsHint') }), F('email', tr('ad.f.email'), 'email', { advanced: true }),
                    F('address', tr('ad.f.address'), 'textarea', { advanced: true }), F('price_list_id', tr('ad.f.priceList'), 'lookup', { lookup: 'price-lists', advanced: true }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'rejection-reasons':
            return {
                slug, title: tr('ad.m.rejection'), noun: tr('ad.n.rejection'), defaultSort: 'name', perms: masters,
                columns: [code(), name(), col('requires_recollection', tr('ad.f.recollect'), { cell: (r) => (r.requires_recollection ? <Badge tone="warning">{tr('ad.yes')}</Badge> : <span className="text-ink-3">{tr('ad.no')}</span>), value: (r) => (r.requires_recollection ? tr('ad.yes') : tr('ad.no')) }), statusCol(tr)],
                filters: [nameF(tr), activeFilter(tr), { key: 'requires_recollection', type: 'boolean', label: tr('ad.f.recollect') }],
                fields: [F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('requires_recollection', tr('ad.f.recollect'), 'switch', { hint: tr('ad.f.recollectHint') }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'units':
            return simple(slug, tr, 'ad.m.units', 'ad.n.unit', 'code', true, false);
        case 'sample-types':
            return simple(slug, tr, 'ad.m.sampleTypes', 'ad.n.sampleType', 'name', true, false);
        case 'methods':
            return simple(slug, tr, 'ad.m.methods', 'ad.n.method', 'name', false, false);
        case 'containers':
            return {
                slug, title: tr('ad.m.containers'), noun: tr('ad.n.container'), defaultSort: 'name', perms: masters,
                columns: [code(), name(), col('cap_colour', tr('ad.f.cap'), { sort: true }), col('additive', tr('ad.f.additive'), { show: 'lg' }), col('volume_ml', tr('ad.f.volume'), { num: true, show: 'lg' }), statusCol(tr)],
                filters: [nameF(tr), { key: 'cap_colour', type: 'text', label: tr('ad.f.cap') }, activeFilter(tr)],
                fields: [F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('cap_colour', tr('ad.f.cap'), 'text'), F('additive', tr('ad.f.additive'), 'text'), F('volume_ml', tr('ad.f.volume'), 'number', { step: '0.1' }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'departments':
            return {
                slug, title: tr('ad.m.departments'), noun: tr('ad.n.department'), defaultSort: 'sort_order', perms: masters,
                columns: [code(), name(), col('sort_order', tr('ad.f.order'), { num: true, sort: true, show: 'lg' }), statusCol(tr)],
                filters: [nameF(tr), activeFilter(tr)],
                fields: [F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('sort_order', tr('ad.f.order'), 'number', { step: '1', hint: tr('ad.f.orderHint') }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'categories':
            return {
                slug, title: tr('ad.m.categories'), noun: tr('ad.n.category'), defaultSort: 'sort_order', perms: perm('tests'),
                columns: [code(), name(), col('department', tr('ad.f.department'), { card: 'meta' }), col('sort_order', tr('ad.f.order'), { num: true, show: 'lg' }), statusCol(tr)],
                filters: [nameF(tr), activeFilter(tr)],
                fields: [F('department_id', tr('ad.f.department'), 'lookup', { lookup: 'departments', required: true }), F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }),
                    F('sort_order', tr('ad.f.order'), 'number', { step: '1' }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'suppliers':
            return {
                slug, title: tr('ad.m.suppliers'), noun: tr('ad.n.supplier'), defaultSort: 'name', perms: perm('suppliers'),
                columns: [code(), name(), col('contact_person', tr('ad.f.contact'), { show: 'lg' }), phone(), col('payment_terms_days', tr('ad.f.terms'), { num: true, show: 'xl' }), statusCol(tr)],
                filters: [codeF(tr), activeFilter(tr)],
                fields: [F('code', tr('ad.f.code'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('contact_person', tr('ad.f.contact'), 'text'), F('phone', tr('ad.f.phone'), 'text'),
                    F('payment_terms_days', tr('ad.f.terms'), 'number', { step: '1' }), F('email', tr('ad.f.email'), 'email', { advanced: true }), F('ntn', tr('ad.f.ntn'), 'text', { advanced: true }), F('address', tr('ad.f.address'), 'textarea', { advanced: true }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'items':
            return {
                slug, title: tr('ad.m.items'), noun: tr('ad.n.item'), defaultSort: 'name', perms: perm('items'),
                columns: [col('sku', tr('ad.f.sku'), { sort: true, required: true, card: 'subtitle', mono: true }), name(), col('category', tr('ad.f.category'), { sort: true, cell: (r) => (r.category ? tr(`ad.icat.${text(r.category)}` as MessageKey) : ''), value: (r) => text(r.category) }),
                    col('uom', tr('ad.f.uom'), { show: 'lg' }), col('reorder_level', tr('ad.f.reorderLevel'), { num: true, show: 'lg' }), col('standard_cost', tr('ad.f.cost'), { num: true, sort: true, show: 'xl' }), statusCol(tr)],
                filters: [{ key: 'category', type: 'select', label: tr('ad.f.category'), options: ITEM_CATS(tr) }, { key: 'sku', type: 'text', label: tr('ad.f.sku') }, activeFilter(tr)],
                fields: [F('sku', tr('ad.f.sku'), 'text', { required: true, upper: true }), F('name', tr('ad.f.name'), 'text', { required: true }), F('category', tr('ad.f.category'), 'select', { options: ITEM_CATS(tr) }), F('uom', tr('ad.f.uom'), 'text', { hint: tr('ad.f.uomHint') }),
                    F('reorder_level', tr('ad.f.reorderLevel'), 'number', { hint: tr('ad.f.reorderHint') }), F('reorder_qty', tr('ad.f.reorderQty'), 'number'), F('preferred_supplier_id', tr('ad.f.supplier'), 'lookup', { lookup: 'suppliers' }),
                    F('track_expiry', tr('ad.f.trackExpiry'), 'switch', { advanced: true }), F('standard_cost', tr('ad.f.cost'), 'money', { advanced: true }), F('storage_condition', tr('ad.f.storage'), 'text', { advanced: true }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'price-lists':
            return {
                slug, title: tr('ad.m.priceLists'), noun: tr('ad.n.priceList'), defaultSort: 'name', perms: { create: 'price_lists.manage', update: 'price_lists.manage', delete: 'price_lists.manage' },
                columns: [name(), col('kind', tr('ad.f.kind'), { sort: true, cell: (r) => tr(`ad.plkind.${text(r.kind)}` as MessageKey), value: (r) => text(r.kind) }), col('items_count', tr('ad.f.prices'), { num: true, show: 'lg' }),
                    col('is_default', tr('ad.f.default'), { cell: (r) => (r.is_default ? <Badge tone="accent">{tr('ad.f.default')}</Badge> : ''), value: (r) => (r.is_default ? tr('ad.yes') : '') }), statusCol(tr)],
                filters: [nameF(tr), { key: 'kind', type: 'select', label: tr('ad.f.kind'), options: PL_KINDS(tr) }, activeFilter(tr)],
                fields: [F('name', tr('ad.f.name'), 'text', { required: true }), F('kind', tr('ad.f.kind'), 'select', { required: true, options: PL_KINDS(tr) }), F('is_default', tr('ad.f.default'), 'switch', { hint: tr('ad.f.defaultHint') }),
                    F('valid_from', tr('ad.f.validFrom'), 'date', { advanced: true }), F('valid_to', tr('ad.f.validTo'), 'date', { advanced: true }), F('is_active', tr('ad.active'), 'switch')],
            };
        case 'qc-materials':
            return {
                slug, title: tr('ad.m.qcMaterials'), noun: tr('ad.n.qcMaterial'), defaultSort: 'name', perms: { create: 'qc.approve', update: 'qc.approve', delete: 'qc.approve' },
                columns: [name(), col('lot_no', tr('ad.f.lot'), { sort: true, mono: true }), col('level', tr('ad.f.level'), { num: true, sort: true }), col('manufacturer', tr('ad.f.manufacturer'), { show: 'lg' }), col('expiry_date', tr('ad.f.expiry'), { sort: true, show: 'lg' }), statusCol(tr)],
                filters: [nameF(tr), { key: 'lot_no', type: 'text', label: tr('ad.f.lot') }, activeFilter(tr)],
                fields: [F('name', tr('ad.f.name'), 'text', { required: true }), F('lot_no', tr('ad.f.lot'), 'text', { required: true }), F('level', tr('ad.f.level'), 'number', { step: '1', hint: tr('ad.f.levelHint') }), F('manufacturer', tr('ad.f.manufacturer'), 'text'), F('expiry_date', tr('ad.f.expiry'), 'date'), F('is_active', tr('ad.active'), 'switch')],
                extra: (row) => <QcTargets materialId={row.id} />,
            };
        default:
            return null;
    }
}

function simple(slug: string, tr: Tr, title: MessageKey, noun: MessageKey, sort: string, hasCode: boolean, _x: boolean): MasterSpec {
    const cols: DataListColumn<Row>[] = [
        ...(hasCode ? [col('code', tr('ad.f.code'), { sort: true, required: true, card: 'subtitle', mono: true })] : []),
        col('name', tr('ad.f.name'), { sort: true, required: true, card: 'title', cell: (r) => String(r.name || r.code || ''), value: (r) => String(r.name || r.code || '') }),
        statusCol(tr),
    ];
    return {
        slug, title: tr(title), noun: tr(noun), defaultSort: sort, perms: masters, columns: cols,
        filters: [nameF(tr), ...(hasCode ? [codeF(tr)] : []), activeFilter(tr)],
        fields: [...(hasCode ? [F('code', tr('ad.f.code'), 'text', { required: true, upper: slug !== 'units' })] : []), F('name', tr('ad.f.name'), 'text', { required: true }), F('is_active', tr('ad.active'), 'switch')],
    };
}
