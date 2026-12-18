<?php

namespace App\Services\Catalog;

use App\Models\Catalog\Test;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Lab\PricingService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tests that nobody has priced yet: active, base price 0 and no positive row in the company's default price list. We never invent prices;
 * this is the one place that says what is missing and the one place that fills a gap (tests.base_price + the default list row, audited).
 */
class MissingPrices
{
    public function __construct(private readonly PricingService $pricing, private readonly AuditLogger $audit, private readonly CurrentTenant $tenant) {}

    /** @return Builder<Test> tenant scoped through the model */
    public function query(): Builder
    {
        $defaultList = $this->pricing->defaultPriceListId();

        return Test::query()->where('tests.is_active', true)->where('tests.base_price', '<=', 0)
            ->when($defaultList !== null, fn (Builder $q) => $q->whereNotExists(fn ($e) => $e->select(DB::raw(1))->from('price_list_items as pli')
                ->whereColumn('pli.company_id', 'tests.company_id')->whereColumn('pli.test_id', 'tests.id')->where('pli.price_list_id', $defaultList)->where('pli.price', '>', 0)));
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    /** Set the walk-in price (base price and the default price list row when there is one). Returns the previous base price. */
    public function setPrice(Test $test, string|int|float $price, User $by, string $source = 'missing_prices'): string
    {
        $company = (string) $this->tenant->companyId();

        return DB::transaction(function () use ($test, $price, $by, $source, $company) {
            $test = Test::query()->whereKey($test->getKey())->lockForUpdate()->firstOrFail();
            $old = (string) $test->base_price;
            $test->forceFill(['base_price' => $price])->save();

            $listId = $this->pricing->defaultPriceListId();
            if ($listId !== null) {
                $updated = DB::table('price_list_items')->where('company_id', $company)->where('price_list_id', $listId)->where('test_id', $test->id)->update(['price' => $price, 'updated_at' => now()]);
                if ($updated === 0) {
                    DB::table('price_list_items')->insert(['id' => Str::uuid7()->toString(), 'company_id' => $company, 'price_list_id' => $listId, 'test_id' => $test->id, 'price' => $price, 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            $this->audit->custom($company, null, 'custom', 'test', $test->id, ['base_price' => $old], ['action' => 'test_price_set', 'price' => (string) $price, 'source' => $source, 'by' => $by->getKey()]);

            return $old;
        });
    }
}
