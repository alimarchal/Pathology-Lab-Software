<?php

namespace Tests\Feature\Catalog;

use Database\Seeders\TestCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PriceSeedingTest extends TestCase
{
    use RefreshDatabase;

    private const LIST = TestCatalogSeeder::PRICE_LIST_NAME;

    private function seeded(): string
    {
        $lab = $this->createLab();
        (new TestCatalogSeeder)->seedCompany($lab['company']->id);

        return $lab['company']->id;
    }

    public function test_seeds_reference_price_list_and_base_prices(): void
    {
        $prices = require database_path('seeders/Catalog/prices.php');
        $company = $this->seeded();

        $list = DB::table('price_lists')->where('company_id', $company)->where('name', self::LIST)->first();
        $this->assertNotNull($list);
        $this->assertTrue((bool) $list->is_default);
        $this->assertSame(count($prices), DB::table('price_list_items')->where('price_list_id', $list->id)->count());

        $code = array_key_first($prices);
        $this->assertEquals($prices[$code], DB::table('tests')->where('company_id', $company)->where('code', $code)->value('base_price'));
    }

    public function test_price_list_name_is_neutral_and_flagged_reference_only(): void
    {
        $this->assertSame('Market reference (median of public lab prices)', TestCatalogSeeder::PRICE_LIST_NAME);
        $this->assertStringNotContainsStringIgnoringCase('chughtai', TestCatalogSeeder::PRICE_LIST_NAME);
        $this->assertStringContainsStringIgnoringCase('review before charging', TestCatalogSeeder::PRICE_NOTE);
    }

    public function test_every_seeded_price_is_positive_multiple_of_ten_for_a_known_active_test(): void
    {
        $prices = require database_path('seeders/Catalog/prices.php');
        $sources = require database_path('seeders/Catalog/prices_sources.php');
        $company = $this->seeded();

        $this->assertGreaterThan(700, count($prices));
        $this->assertSame(array_keys($prices), array_keys($sources));
        foreach ($prices as $code => $price) {
            $this->assertIsInt($price, $code);
            $this->assertGreaterThan(0, $price, $code);
            $this->assertSame(0, $price % 10, "$code price $price is not a multiple of 10");
            $this->assertContains($sources[$code], [1, 2], $code);
        }
        $known = DB::table('tests')->where('company_id', $company)->whereNull('deleted_at')->pluck('code')->map(fn ($c) => mb_strtolower($c))->flip();
        foreach (array_keys($prices) as $code) {
            $this->assertTrue($known->has(mb_strtolower($code)), "$code is priced but is not in the seeded catalog");
        }
        // lab, imaging and narrative tests all carry reference prices
        $byKind = DB::table('tests')->where('company_id', $company)->where('base_price', '>', 0)->selectRaw('kind, count(*) c')->groupBy('kind')->pluck('c', 'kind');
        $this->assertGreaterThan(400, $byKind['lab']);
        $this->assertGreaterThan(250, $byKind['imaging']);
        $this->assertSame(count($prices), $byKind->sum());
    }

    public function test_legacy_named_list_is_renamed_in_place_not_duplicated(): void
    {
        $prices = require database_path('seeders/Catalog/prices.php');
        $lab = $this->createLab();
        $company = $lab['company']->id;
        $legacyId = $this->ins('price_lists', ['company_id' => $company, 'name' => TestCatalogSeeder::LEGACY_PRICE_LIST_NAME, 'kind' => 'walk_in', 'is_default' => true, 'is_active' => true]);

        (new TestCatalogSeeder)->seedCompany($company);
        (new TestCatalogSeeder)->seedCompany($company, refresh: true);

        $this->assertSame(0, DB::table('price_lists')->where('company_id', $company)->where('name', TestCatalogSeeder::LEGACY_PRICE_LIST_NAME)->count());
        $this->assertSame(1, DB::table('price_lists')->where('company_id', $company)->count());
        $this->assertSame(TestCatalogSeeder::PRICE_LIST_NAME, DB::table('price_lists')->where('company_id', $company)->value('name'));
        $this->assertSame($legacyId, DB::table('price_lists')->where('company_id', $company)->value('id'));
        $this->assertSame(count($prices), DB::table('price_list_items')->where('price_list_id', $legacyId)->count());
    }

    public function test_second_run_and_refresh_do_not_change_anything_or_overwrite_lab_edits(): void
    {
        $prices = require database_path('seeders/Catalog/prices.php');
        $company = $this->seeded();
        $code = array_key_first($prices);
        $testId = DB::table('tests')->where('company_id', $company)->where('code', $code)->value('id');
        $listId = DB::table('price_lists')->where('company_id', $company)->where('name', self::LIST)->value('id');

        DB::table('tests')->where('id', $testId)->update(['base_price' => 12345]);
        DB::table('price_list_items')->where('price_list_id', $listId)->where('test_id', $testId)->update(['price' => 54321]);
        $items = DB::table('price_list_items')->where('price_list_id', $listId)->count();

        (new TestCatalogSeeder)->seedCompany($company);
        (new TestCatalogSeeder)->seedCompany($company, refresh: true);

        $this->assertSame($items, DB::table('price_list_items')->where('price_list_id', $listId)->count());
        $this->assertEquals(12345, DB::table('tests')->where('id', $testId)->value('base_price'));
        $this->assertEquals(54321, DB::table('price_list_items')->where('price_list_id', $listId)->where('test_id', $testId)->value('price'));
        $this->assertSame(1, DB::table('price_lists')->where('company_id', $company)->where('name', self::LIST)->count());
    }

    public function test_existing_default_list_is_not_displaced(): void
    {
        $lab = $this->createLab();
        $company = $lab['company']->id;
        $this->ins('price_lists', ['company_id' => $company, 'name' => 'Corporate', 'kind' => 'walk_in', 'is_default' => true, 'is_active' => true]);

        (new TestCatalogSeeder)->seedCompany($company);

        $this->assertFalse((bool) DB::table('price_lists')->where('company_id', $company)->where('name', self::LIST)->value('is_default'));
        $this->assertSame(1, DB::table('price_lists')->where('company_id', $company)->where('is_default', true)->count());
    }

    public function test_import_prices_command_upserts_and_reports_unknown_codes(): void
    {
        $prices = require database_path('seeders/Catalog/prices.php');
        $company = $this->seeded();
        $codes = array_slice(array_keys($prices), 0, 2);

        $file = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($file, "code,price\n{$codes[0]},999\n{$codes[1]},\"1,250.50\"\nNOPE-1,10\n{$codes[0]},abc\n");

        $this->artisan('lab:import-prices', ['company' => $company, 'file' => $file, '--list' => 'Client tariff', '--set-base' => true])
            ->expectsOutputToContain('unknown code')
            ->assertSuccessful();

        $listId = DB::table('price_lists')->where('company_id', $company)->where('name', 'Client tariff')->value('id');
        $this->assertNotNull($listId);
        $this->assertSame(2, DB::table('price_list_items')->where('price_list_id', $listId)->count());
        $t0 = DB::table('tests')->where('company_id', $company)->where('code', $codes[0])->value('id');
        $this->assertEquals(999, DB::table('price_list_items')->where('price_list_id', $listId)->where('test_id', $t0)->value('price'));
        $this->assertEquals(999, DB::table('tests')->where('id', $t0)->value('base_price'));

        // re-import with a changed price updates rather than duplicates; dry run changes nothing
        file_put_contents($file, "code,price\n{$codes[0]},1000\n");
        $this->artisan('lab:import-prices', ['company' => $company, 'file' => $file, '--list' => 'Client tariff', '--dry-run' => true])->assertSuccessful();
        $this->assertEquals(999, DB::table('price_list_items')->where('price_list_id', $listId)->where('test_id', $t0)->value('price'));
        $this->artisan('lab:import-prices', ['company' => $company, 'file' => $file, '--list' => 'Client tariff'])->assertSuccessful();
        $this->assertEquals(1000, DB::table('price_list_items')->where('price_list_id', $listId)->where('test_id', $t0)->value('price'));
        $this->assertSame(2, DB::table('price_list_items')->where('price_list_id', $listId)->count());

        unlink($file);
    }

    public function test_import_prices_rejects_bad_header_and_unknown_company(): void
    {
        $company = $this->seeded();
        $file = tempnam(sys_get_temp_dir(), 'prices');
        file_put_contents($file, "foo,bar\n1,2\n");

        $this->artisan('lab:import-prices', ['company' => $company, 'file' => $file])->assertFailed();
        $this->artisan('lab:import-prices', ['company' => 'no-such-company', 'file' => $file])->assertFailed();
        unlink($file);
    }

    public function test_qualitative_urine_defaults_are_seeded(): void
    {
        $company = $this->seeded();
        $n = DB::table('test_parameters')->where('company_id', $company)->where('allow_default', true)->count();
        $this->assertGreaterThan(10, $n);
        $this->assertSame(0, DB::table('test_parameters')->where('company_id', $company)->where('allow_default', true)->whereNull('default_value')->count());
    }
}
