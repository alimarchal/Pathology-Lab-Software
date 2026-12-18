<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Models\Lab\PriceList;
use App\Services\Catalog\PriceImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Prices of tests / packages inside one price list, bulk edit, copy with markup, CSV import (same parser as `lab:import-prices`). */
class PriceListController extends AdminController
{
    public function __construct(private readonly PriceImporter $importer) {}

    public function items(Request $request, string $list): JsonResponse
    {
        $pl = PriceList::query()->findOrFail($list);
        $packages = $request->query('type') === 'package';

        $base = $packages ? Package::query()->select('packages.id', 'packages.code', 'packages.name', 'packages.price as base_price')
            : Test::query()->select('tests.id', 'tests.code', 'tests.name', 'tests.base_price', 'tests.department_id');
        $col = $packages ? 'package_id' : 'test_id';
        $table = $packages ? 'packages' : 'tests';
        $base->leftJoin('price_list_items as pli', fn ($j) => $j->on("pli.{$col}", '=', "{$table}.id")->where('pli.price_list_id', $pl->id))->addSelect('pli.price as list_price');

        $page = QueryBuilder::for($base)
            ->allowedFilters(
                AllowedFilter::callback('search', fn ($q, $v) => $q->where(fn ($w) => $w->where("{$table}.name", 'ilike', "%{$v}%")->orWhere("{$table}.code", 'ilike', "%{$v}%"))),
                AllowedFilter::callback('department_id', fn ($q, $v) => $packages ? $q : $q->where('tests.department_id', $v)),
                AllowedFilter::callback('priced', fn ($q, $v) => filter_var($v, FILTER_VALIDATE_BOOLEAN) ? $q->whereNotNull('pli.price') : $q->whereNull('pli.price')),
            )
            ->allowedSorts('name', 'code', 'list_price')->defaultSort('name')
            ->paginate($this->perPage($request, 50))->withQueryString();

        $page->through(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'name' => $r->name, 'base_price' => (string) $r->base_price, 'list_price' => $r->list_price === null ? null : (string) $r->list_price]);

        return response()->json($page);
    }

    public function setItems(Request $request, string $list): JsonResponse
    {
        $pl = PriceList::query()->findOrFail($list);
        $d = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.test_id' => ['nullable', 'uuid', Rule::exists('tests', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'items.*.package_id' => ['nullable', 'uuid', Rule::exists('packages', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')], 'items.*.price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        DB::transaction(function () use ($pl, $d) {
            foreach ($d['items'] as $row) {
                $col = ! empty($row['test_id']) ? 'test_id' : 'package_id';
                $target = $row[$col] ?? null;
                if ($target === null) {
                    continue;
                }
                $q = DB::table('price_list_items')->where('price_list_id', $pl->id)->where($col, $target);
                if ($row['price'] === null || $row['price'] === '') {
                    $q->delete();
                } elseif ($q->exists()) {
                    $q->update(['price' => $row['price'], 'updated_at' => now()]);
                } else {
                    DB::table('price_list_items')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $this->companyId(), 'price_list_id' => $pl->id, $col => $target, 'price' => $row['price']]);
                }
            }
        });
        $this->auditAction('price_list_items_changed', 'price_list', $pl->id, null, ['rows' => count($d['items'])]);

        return $this->ok('Prices saved.');
    }

    /** Copy every price from another list, optionally with a +/- percentage (rounded to whole rupees). */
    public function copy(Request $request, string $list): JsonResponse
    {
        $pl = PriceList::query()->findOrFail($list);
        $d = $request->validate(['from_list_id' => ['required', 'uuid', 'different:'.$pl->id, Rule::exists('price_lists', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')], 'percent' => ['sometimes', 'numeric', 'between:-90,500'], 'overwrite' => ['sometimes', 'boolean']]);
        $factor = 1 + ((float) ($d['percent'] ?? 0)) / 100;

        $n = DB::transaction(function () use ($pl, $d, $factor) {
            $existing = DB::table('price_list_items')->where('price_list_id', $pl->id)->get(['id', 'test_id', 'package_id'])->keyBy(fn ($r) => ($r->test_id ?? 'p'.$r->package_id));
            $count = 0;
            foreach (DB::table('price_list_items')->forCompany()->where('price_list_id', $d['from_list_id'])->get() as $src) {
                $key = $src->test_id ?? 'p'.$src->package_id;
                $price = round((float) $src->price * $factor);
                if ($e = $existing->get($key)) {
                    if (! ($d['overwrite'] ?? false)) {
                        continue;
                    }
                    DB::table('price_list_items')->forCompany()->where('id', $e->id)->update(['price' => $price, 'updated_at' => now()]);
                } else {
                    DB::table('price_list_items')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $this->companyId(), 'price_list_id' => $pl->id, 'test_id' => $src->test_id, 'package_id' => $src->package_id, 'price' => $price]);
                }
                $count++;
            }

            return $count;
        });
        $this->auditAction('price_list_copied', 'price_list', $pl->id, null, ['from' => $d['from_list_id'], 'rows' => $n]);

        return $this->ok("{$n} price(s) copied.", ['copied' => $n]);
    }

    /** multipart `file` (CSV code,price). `dry_run=1` validates and reports without saving. */
    public function import(Request $request, string $list): JsonResponse
    {
        $pl = PriceList::query()->findOrFail($list);
        $d = $request->validate(['file' => ['required', 'file', 'max:2048', 'mimes:csv,txt'], 'dry_run' => ['sometimes', 'boolean'], 'set_base' => ['sometimes', 'boolean']]);

        [$rows, $warnings] = $this->importer->parse($request->file('file')->getRealPath());

        if ($rows === null) {
            return response()->json(['message' => $warnings[0] ?? 'Unusable file.', 'errors' => ['file' => $warnings]], 422);
        }

        $dry = (bool) ($d['dry_run'] ?? false);
        $stats = $this->importer->apply($this->companyId(), $pl->id, $rows, (bool) ($d['set_base'] ?? false), $dry);

        if (! $dry) {
            $this->auditAction('price_list_imported', 'price_list', $pl->id, null, ['rows' => count($rows)] + array_diff_key($stats, ['unknown' => 1]));
        }

        return $this->ok($dry ? 'Checked, nothing saved.' : 'Prices imported.', ['rows' => count($rows), 'dry_run' => $dry, 'warnings' => array_slice($warnings, 0, 50)] + $stats);
    }
}
