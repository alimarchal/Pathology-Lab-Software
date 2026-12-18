<?php

namespace App\Support\Admin;

use App\Models\Catalog\TestCategory;
use App\Models\Inventory\Item;
use App\Models\Inventory\Supplier;
use App\Models\Lab\Container;
use App\Models\Lab\Department;
use App\Models\Lab\Method;
use App\Models\Lab\PriceList;
use App\Models\Lab\RejectionReason;
use App\Models\Lab\SampleType;
use App\Models\Lab\Unit;
use App\Models\Party\CollectionCentre;
use App\Models\Party\CorporateClient;
use App\Models\Party\Referrer;
use App\Models\Quality\QcMaterial;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Spatie\QueryBuilder\AllowedFilter;

/** Registry of the generic master-data resources. Add a resource = add one entry here (+ a nav card); no controller code. */
final class Masters
{
    /** @var array<string, MasterDefinition>|null */
    private static ?array $all = null;

    /** @return array<string, MasterDefinition> */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    public static function get(string $slug): MasterDefinition
    {
        return self::all()[$slug] ?? abort(404);
    }

    private static function code(?object $m, string $company, string $table, int $max = 30): array
    {
        return [($m ? 'sometimes' : 'required'), 'string', "max:{$max}", 'regex:/^[A-Za-z0-9_.\/-]+$/'];
    }

    private static function exists(string $table, string $company): Exists
    {
        return Rule::exists($table, 'id')->where('company_id', $company)->whereNull('deleted_at');
    }

    /** @return array<string, MasterDefinition> */
    private static function build(): array
    {
        $req = fn (?object $m) => $m ? 'sometimes' : 'required';
        $active = ['sometimes', 'boolean'];
        $text = fn (bool $partial = true) => $partial ? AllowedFilter::partial('name') : AllowedFilter::exact('name');
        $search = fn (array $cols) => AllowedFilter::callback('search', fn ($q, $v) => $q->where(function ($w) use ($cols, $v) {
            foreach ($cols as $c) {
                $w->orWhere($c, 'ilike', '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $v).'%');
            }
        }));
        $active_f = AllowedFilter::exact('is_active');
        $perm = fn (string $group) => ['view' => "{$group}.view", 'create' => "{$group}.create", 'update' => "{$group}.update", 'delete' => "{$group}.delete"];
        $masters = ['view' => 'masters.view', 'create' => 'masters.manage', 'update' => 'masters.manage', 'delete' => 'masters.manage'];

        $defs = [
            new MasterDefinition('referrers', 'Referrers', Referrer::class, $perm('referrers'),
                ['id', 'code', 'name', 'kind', 'specialization', 'qualification', 'pmdc_no', 'phone', 'email', 'address', 'default_price_list_id', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::exact('kind'), AllowedFilter::partial('specialization'), $active_f, AllowedFilter::exact('default_price_list_id'), $search(['name', 'code', 'phone', 'specialization'])],
                ['name', 'code', 'kind', 'created_at'], 'name',
                fn ($m, $c) => [
                    'code' => self::code($m, $c, 'referrers'), 'name' => [$req($m), 'string', 'max:200'], 'kind' => [$req($m), 'in:doctor,hospital,clinic,agent'],
                    'specialization' => ['nullable', 'string', 'max:120'], 'qualification' => ['nullable', 'string', 'max:200'], 'pmdc_no' => ['nullable', 'string', 'max:40'],
                    'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:500'],
                    'default_price_list_id' => ['nullable', 'uuid', self::exists('price_lists', $c)], 'is_active' => $active,
                ],
                usage: [['orders', 'referrer_id', false]], upper: ['code']),

            new MasterDefinition('collection-centres', 'Collection centres', CollectionCentre::class, $perm('collection_centres'),
                ['id', 'branch_id', 'code', 'name', 'contact_person', 'phone', 'address', 'city', 'price_list_id', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::partial('city'), $active_f, AllowedFilter::exact('branch_id'), AllowedFilter::exact('price_list_id'), $search(['name', 'code', 'contact_person', 'phone'])],
                ['name', 'code', 'city', 'created_at'], 'name',
                fn ($m, $c) => [
                    'branch_id' => [$m ? 'prohibited' : 'required', 'uuid', Rule::exists('branches', 'id')->where('company_id', $c)],
                    'code' => self::code($m, $c, 'collection_centres'), 'name' => [$req($m), 'string', 'max:200'], 'contact_person' => ['nullable', 'string', 'max:150'],
                    'phone' => ['nullable', 'string', 'max:30'], 'address' => ['nullable', 'string', 'max:500'], 'city' => ['nullable', 'string', 'max:100'],
                    'price_list_id' => ['nullable', 'uuid', self::exists('price_lists', $c)], 'is_active' => $active,
                ],
                usage: [['orders', 'collection_centre_id', false]], upper: ['code'], branchScoped: true),

            new MasterDefinition('corporate-clients', 'Corporate clients', CorporateClient::class, $perm('corporate_clients'),
                ['id', 'code', 'name', 'contact_person', 'phone', 'email', 'address', 'price_list_id', 'credit_limit', 'payment_terms_days', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), $active_f, AllowedFilter::exact('price_list_id'), $search(['name', 'code', 'contact_person', 'phone', 'email'])],
                ['name', 'code', 'credit_limit', 'created_at'], 'name',
                fn ($m, $c) => [
                    'code' => self::code($m, $c, 'corporate_clients'), 'name' => [$req($m), 'string', 'max:200'], 'contact_person' => ['nullable', 'string', 'max:150'],
                    'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:500'],
                    'price_list_id' => ['nullable', 'uuid', self::exists('price_lists', $c)], 'credit_limit' => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
                    'payment_terms_days' => ['sometimes', 'integer', 'between:0,365'], 'is_active' => $active,
                ],
                usage: [['orders', 'corporate_client_id', false]], upper: ['code']),

            new MasterDefinition('rejection-reasons', 'Rejection reasons', RejectionReason::class, $masters,
                ['id', 'code', 'name', 'requires_recollection', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), $active_f, AllowedFilter::exact('requires_recollection')],
                ['name', 'code'], 'name',
                fn ($m, $c) => ['code' => self::code($m, $c, 'rejection_reasons'), 'name' => [$req($m), 'string', 'max:150'], 'requires_recollection' => ['sometimes', 'boolean'], 'is_active' => $active],
                upper: ['code']),

            new MasterDefinition('units', 'Units', Unit::class, $masters,
                ['id', 'code', 'name', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), $active_f],
                ['name', 'code'], 'code',
                fn ($m, $c) => ['code' => [$req($m), 'string', 'max:30'], 'name' => [$req($m), 'string', 'max:100'], 'is_active' => $active],
                usage: [['test_parameters', 'unit_id', true]]),

            new MasterDefinition('sample-types', 'Sample types', SampleType::class, $masters,
                ['id', 'code', 'name', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), $active_f],
                ['name', 'code'], 'name',
                fn ($m, $c) => ['code' => self::code($m, $c, 'sample_types'), 'name' => [$req($m), 'string', 'max:100'], 'is_active' => $active],
                usage: [['tests', 'sample_type_id', true]], upper: ['code']),

            new MasterDefinition('containers', 'Containers', Container::class, $masters,
                ['id', 'code', 'name', 'cap_colour', 'additive', 'volume_ml', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::partial('cap_colour'), $active_f],
                ['name', 'code', 'cap_colour'], 'name',
                fn ($m, $c) => [
                    'code' => self::code($m, $c, 'containers'), 'name' => [$req($m), 'string', 'max:100'], 'cap_colour' => ['nullable', 'string', 'max:30'],
                    'additive' => ['nullable', 'string', 'max:60'], 'volume_ml' => ['nullable', 'numeric', 'gt:0', 'max:1000'], 'is_active' => $active,
                ],
                usage: [['tests', 'container_id', true]], upper: ['code']),

            new MasterDefinition('methods', 'Methods', Method::class, $masters,
                ['id', 'name', 'is_active'],
                fn () => [AllowedFilter::partial('name'), $active_f],
                ['name'], 'name',
                fn ($m, $c) => ['name' => [$req($m), 'string', 'max:150'], 'is_active' => $active],
                usage: [['tests', 'method_id', true], ['reference_ranges', 'method_id', true]]),

            new MasterDefinition('departments', 'Departments', Department::class, $masters,
                ['id', 'code', 'name', 'sort_order', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), $active_f],
                ['name', 'code', 'sort_order'], 'sort_order',
                fn ($m, $c) => ['code' => self::code($m, $c, 'departments'), 'name' => [$req($m), 'string', 'max:150'], 'sort_order' => ['sometimes', 'integer', 'between:0,10000'], 'is_active' => $active],
                usage: [['tests', 'department_id', true], ['test_categories', 'department_id', true]], upper: ['code']),

            new MasterDefinition('categories', 'Test categories', TestCategory::class, ['view' => 'tests.view', 'create' => 'tests.create', 'update' => 'tests.update', 'delete' => 'tests.delete'],
                ['id', 'department_id', 'code', 'name', 'sort_order', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::exact('department_id'), $active_f],
                ['name', 'code', 'sort_order'], 'sort_order',
                fn ($m, $c) => [
                    'department_id' => [$req($m), 'uuid', self::exists('departments', $c)], 'code' => self::code($m, $c, 'test_categories'), 'name' => [$req($m), 'string', 'max:150'],
                    'sort_order' => ['sometimes', 'integer', 'between:0,10000'], 'is_active' => $active,
                ],
                with: ['department'], usage: [['tests', 'category_id', true]], upper: ['code'],
                present: fn ($m) => ['department' => $m->department?->name]),

            new MasterDefinition('suppliers', 'Suppliers', Supplier::class, $perm('suppliers'),
                ['id', 'code', 'name', 'contact_person', 'phone', 'email', 'address', 'ntn', 'payment_terms_days', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('code'), $active_f, $search(['name', 'code', 'contact_person', 'phone', 'email'])],
                ['name', 'code', 'created_at'], 'name',
                fn ($m, $c) => [
                    'code' => self::code($m, $c, 'suppliers'), 'name' => [$req($m), 'string', 'max:200'], 'contact_person' => ['nullable', 'string', 'max:150'], 'phone' => ['nullable', 'string', 'max:30'],
                    'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:500'], 'ntn' => ['nullable', 'string', 'max:30'],
                    'payment_terms_days' => ['sometimes', 'integer', 'between:0,365'], 'is_active' => $active,
                ],
                usage: [['purchase_orders', 'supplier_id', false], ['items', 'preferred_supplier_id', true]], upper: ['code']),

            new MasterDefinition('items', 'Stock items', Item::class, $perm('items'),
                ['id', 'sku', 'name', 'category', 'uom', 'reorder_level', 'reorder_qty', 'track_expiry', 'standard_cost', 'preferred_supplier_id', 'storage_condition', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('sku'), AllowedFilter::exact('category'), $active_f, AllowedFilter::exact('preferred_supplier_id'), AllowedFilter::exact('track_expiry'), $search(['name', 'sku'])],
                ['name', 'sku', 'category', 'standard_cost'], 'name',
                fn ($m, $c) => [
                    'sku' => self::code($m, $c, 'items', 40), 'name' => [$req($m), 'string', 'max:200'], 'category' => ['sometimes', 'in:reagent,consumable,kit,calibrator,control,general'], 'uom' => ['sometimes', 'string', 'max:20'],
                    'reorder_level' => ['sometimes', 'numeric', 'min:0', 'max:99999999'], 'reorder_qty' => ['sometimes', 'numeric', 'min:0', 'max:99999999'], 'track_expiry' => ['sometimes', 'boolean'],
                    'standard_cost' => ['sometimes', 'numeric', 'min:0', 'max:99999999'], 'preferred_supplier_id' => ['nullable', 'uuid', self::exists('suppliers', $c)],
                    'storage_condition' => ['nullable', 'string', 'max:80'], 'is_active' => $active,
                ],
                usage: [['stock_batches', 'item_id', false], ['test_consumables', 'item_id', false], ['purchase_order_lines', 'item_id', false]]),

            new MasterDefinition('price-lists', 'Price lists', PriceList::class, ['view' => 'price_lists.view', 'create' => 'price_lists.manage', 'update' => 'price_lists.manage', 'delete' => 'price_lists.manage'],
                ['id', 'name', 'kind', 'is_default', 'valid_from', 'valid_to', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::exact('kind'), $active_f, AllowedFilter::exact('is_default')],
                ['name', 'kind', 'created_at'], 'name',
                fn ($m, $c) => [
                    'name' => [$req($m), 'string', 'max:150'], 'kind' => [$req($m), 'in:walk_in,corporate,referrer,centre,insurance'], 'is_default' => ['sometimes', 'boolean'],
                    'valid_from' => ['nullable', 'date'], 'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'], 'is_active' => $active,
                ],
                usage: [['orders', 'price_list_id', false], ['branches', 'price_list_id', true], ['corporate_clients', 'price_list_id', true], ['collection_centres', 'price_list_id', true], ['referrers', 'default_price_list_id', true]],
                present: fn ($m) => ['items_count' => (int) DB::table('price_list_items')->forCompany()->where('price_list_id', $m->id)->count()],
                saving: function (Model $m, array $data) {
                    // only one default per company (partial unique index): demote the current one first
                    if (($data['is_default'] ?? false) === true) {
                        PriceList::query()->where('is_default', true)->when($m->exists, fn ($q) => $q->whereKeyNot($m->getKey()))->update(['is_default' => false]);
                    }
                }),

            new MasterDefinition('qc-materials', 'QC materials', QcMaterial::class, ['view' => 'qc.view', 'create' => 'qc.approve', 'update' => 'qc.approve', 'delete' => 'qc.approve'],
                ['id', 'name', 'manufacturer', 'lot_no', 'level', 'expiry_date', 'is_active'],
                fn () => [AllowedFilter::partial('name'), AllowedFilter::partial('lot_no'), AllowedFilter::exact('level'), $active_f],
                ['name', 'lot_no', 'level', 'expiry_date'], 'name',
                fn ($m, $c) => [
                    'name' => [$req($m), 'string', 'max:150'], 'manufacturer' => ['nullable', 'string', 'max:120'], 'lot_no' => [$req($m), 'string', 'max:60'],
                    'level' => ['sometimes', 'integer', 'between:1,5'], 'expiry_date' => ['nullable', 'date'], 'is_active' => $active,
                ],
                usage: [['qc_runs', 'material_id', false]]),
        ];

        $out = [];
        foreach ($defs as $d) {
            $out[$d->slug] = $d;
        }

        return $out;
    }
}
