<?php

namespace App\Services\Lab;

use App\Exceptions\LabRuleViolation;
use App\Models\Catalog\Package;
use App\Models\Catalog\Test;
use App\Support\Lab\Money;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns "these tests / packages for this patient" into priced lines.
 * Price = the order's price list row; a test missing from that list falls back to the company default list, then to the catalog base price.
 * The resulting number is a SNAPSHOT copied onto order_items / invoice_items: later catalog or price-list edits never touch an issued order.
 */
class PricingService
{
    /**
     * Price list for an order, most specific first: explicit > corporate contract > collection centre > referrer tariff > company default.
     */
    public function resolvePriceListId(?string $explicit, ?object $corporate, ?object $centre, ?object $referrer): ?string
    {
        foreach ([$explicit, $corporate?->price_list_id ?? null, $centre?->price_list_id ?? null, $referrer?->default_price_list_id ?? null] as $candidate) {
            if ($candidate !== null && $this->usablePriceList($candidate)) {
                return $candidate;
            }
        }

        return $this->defaultPriceListId();
    }

    public function defaultPriceListId(): ?string
    {
        $row = DB::table('price_lists')->where('company_id', $this->company())->where('is_default', true)->where('is_active', true)->whereNull('deleted_at')->value('id');

        return $row;
    }

    private function usablePriceList(string $id): bool
    {
        $today = now()->toDateString();

        return DB::table('price_lists')->where('company_id', $this->company())->where('id', $id)->where('is_active', true)->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->exists();
    }

    /**
     * @param  list<array{type: string, id: string}>  $items
     * @return array{lines: list<array<string, mixed>>, tests: Collection<string, Test>, warnings: list<string>}
     */
    public function basket(array $items, ?string $priceListId, string $patientSex, array $existingTestIds = []): array
    {
        $testIds = collect($items)->where('type', 'test')->pluck('id')->all();
        $packageIds = collect($items)->where('type', 'package')->pluck('id')->all();

        if (count($testIds) !== count(array_unique($testIds)) || count($packageIds) !== count(array_unique($packageIds))) {
            throw new LabRuleViolation('The same test or package was added twice.', 'duplicate_item');
        }

        $tests = $testIds === [] ? collect() : Test::query()->whereIn('id', $testIds)->where('is_active', true)->get()->keyBy('id');
        $packages = $packageIds === [] ? collect() : Package::query()->whereIn('id', $packageIds)->where('is_active', true)->get()->keyBy('id');

        foreach ($testIds as $id) {
            $tests->has($id) || throw new LabRuleViolation('A requested test does not exist or is inactive.', 'unknown_test', 422, ['id' => $id]);
        }
        foreach ($packageIds as $id) {
            $packages->has($id) || throw new LabRuleViolation('A requested package does not exist or is inactive.', 'unknown_package', 422, ['id' => $id]);
        }

        $pkgItems = $packageIds === [] ? collect() : DB::table('package_items')->where('company_id', $this->company())->whereIn('package_id', $packageIds)->orderBy('sort_order')->get(['package_id', 'test_id']);
        $childTests = $pkgItems->isEmpty() ? collect() : Test::query()->whereIn('id', $pkgItems->pluck('test_id')->unique()->all())->where('is_active', true)->get()->keyBy('id');

        $prices = $this->priceMap($priceListId, $testIds, $packageIds);

        $lines = [];
        $leaf = collect();
        $warnings = [];
        $existing = array_flip($existingTestIds);

        foreach ($testIds as $id) {
            isset($existing[$id]) && throw new LabRuleViolation('A requested test is already on this order.', 'duplicate_item', 422, ['id' => $id]);
        }

        // explicit tests first: they win the single line a test may have on an order
        foreach ($items as $item) {
            if ($item['type'] !== 'test') {
                continue;
            }
            $t = $tests[$item['id']];
            $this->assertApplicable($t, $patientSex);
            $lines[] = ['type' => 'test', 'id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'price_cents' => $this->testPrice($t, $prices), 'test' => $t, 'children' => []];
            $leaf->put($t->id, $t);
        }

        foreach ($items as $item) {
            if ($item['type'] !== 'package') {
                continue;
            }
            $p = $packages[$item['id']];
            $children = [];
            foreach ($pkgItems->where('package_id', $p->id) as $pi) {
                $child = $childTests[$pi->test_id] ?? null;
                if ($child === null) {
                    continue; // inactive/removed test inside a package is skipped; the package price stays
                }
                if ($leaf->has($child->id) || isset($existing[$child->id])) {
                    $warnings[] = "{$child->name} is already on this order; the package line does not repeat it.";

                    continue;
                }
                $this->assertApplicable($child, $patientSex);
                $children[] = $child;
                $leaf->put($child->id, $child);
            }
            $lines[] = ['type' => 'package', 'id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'price_cents' => $prices['package'][$p->id] ?? Money::cents($p->price), 'package' => $p, 'children' => $children];
        }

        return ['lines' => $lines, 'tests' => $leaf, 'warnings' => $warnings];
    }

    /** @return array{test: array<string, int>, package: array<string, int>} */
    private function priceMap(?string $priceListId, array $testIds, array $packageIds): array
    {
        $map = ['test' => [], 'package' => []];
        $defaultId = $this->defaultPriceListId();
        $listIds = array_values(array_unique(array_filter([$defaultId, $priceListId])));
        if ($listIds === [] || ($testIds === [] && $packageIds === [])) {
            return $map;
        }

        $rows = DB::table('price_list_items')->where('company_id', $this->company())->whereIn('price_list_id', $listIds)
            ->where(fn ($q) => $q->whereIn('test_id', $testIds ?: [null])->orWhereIn('package_id', $packageIds ?: [null]))
            ->get(['price_list_id', 'test_id', 'package_id', 'price']);

        // default list first, the chosen list overwrites it
        foreach ($rows->sortBy(fn ($r) => $r->price_list_id === $priceListId ? 1 : 0) as $r) {
            if ($r->test_id !== null) {
                $map['test'][$r->test_id] = Money::cents($r->price);
            } else {
                $map['package'][$r->package_id] = Money::cents($r->price);
            }
        }

        return $map;
    }

    private function testPrice(Test $t, array $prices): int
    {
        return $prices['test'][$t->id] ?? Money::cents($t->base_price);
    }

    private function assertApplicable(Test $t, string $sex): void
    {
        if ($t->applicable_sex !== 'any' && $t->applicable_sex !== $sex) {
            throw new LabRuleViolation("{$t->name} is not applicable for a {$sex} patient.", 'test_not_applicable', 422, ['test_id' => $t->id]);
        }
    }

    private function company(): string
    {
        return (string) app(CurrentTenant::class)->companyId();
    }
}
