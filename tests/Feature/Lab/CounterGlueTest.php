<?php

namespace Tests\Feature\Lab;

use App\Models\Billing\Coupon;
use App\Models\Billing\Invoice;
use App\Services\Reports\Print\PrintDataBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Endpoints added for the counter UI: catalog / referrer / centre / corporate search, patient summary, coupon admin, discounts report. */
class CounterGlueTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab();
        $this->asSystem(fn () => $this->ins('discount_policies', ['company_id' => $this->lab['company']->id, 'scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => 5, 'requires_reason' => true]));
    }

    private function cid(): string
    {
        return $this->lab['company']->id;
    }

    // ---------------------------------------------------------------- catalog search

    public function test_catalog_search_matches_code_name_and_alias_and_prices_from_the_default_list(): void
    {
        $this->asSystem(fn () => $this->ins('test_aliases', ['company_id' => $this->cid(), 'test_id' => $this->lab['hb']->id, 'alias' => 'Haemoglobin']));

        $byCode = $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=HB')->assertOk()->json();
        $this->assertSame('HB', $byCode['data'][0]['code']);
        $this->assertSame('300.00', $byCode['data'][0]['price']);
        $this->assertSame($this->lab['price_list_id'], $byCode['price_list_id']);

        $byAlias = $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=haemoglo')->assertOk()->json('data');
        $this->assertSame(['HB'], array_column($byAlias, 'code'));
        $this->assertContains('Haemoglobin', $byAlias[0]['aliases']);

        $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=zzzz')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_catalog_search_escapes_like_wildcards(): void
    {
        $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=_')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_catalog_filters_by_department_kind_and_ids_and_lists_departments(): void
    {
        $dept = $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?department_id='.$this->lab['bio']->id)->assertOk()->json();
        $this->assertEqualsCanonicalizing(['GLU', 'LIP'], array_column($dept['data'], 'code'));
        $this->assertNotEmpty($dept['departments']);

        $pkgs = $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?kind=package')->assertOk()->json('data');
        $this->assertSame(['package'], array_unique(array_column($pkgs, 'type')));
        $this->assertSame('450.00', $pkgs[0]['price']);
        $this->assertEqualsCanonicalizing(['Hemoglobin', 'WBC Count'], $pkgs[0]['includes']);

        $ids = $this->lab['hb']->id.','.$this->lab['wbc']->id;
        $this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?kind=test&ids='.$ids)->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_catalog_requires_a_counter_permission(): void
    {
        $this->as($this->staff($this->lab, 'Store Keeper'))->getJson('/lab/lookup/catalog')->assertForbidden();
    }

    public function test_popular_returns_the_most_ordered_tests(): void
    {
        $this->openShift($this->lab);
        $patient = $this->patient($this->lab);
        foreach ([[$this->lab['hb']], [$this->lab['hb'], $this->lab['glu']]] as $tests) {
            $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => array_map(fn ($t) => ['type' => 'test', 'id' => $t->id], $tests)])->assertCreated();
        }
        $popular = $this->as($this->lab['reception'])->getJson('/lab/lookup/popular')->assertOk()->json('data');
        $this->assertSame($this->lab['hb']->id, $popular[0]);
        $this->assertContains($this->lab['glu']->id, $popular);
    }

    // ---------------------------------------------------------------- referrer / centre / corporate search

    public function test_party_searches_filter_by_text_and_id_and_stay_inside_the_company(): void
    {
        $this->asSystem(function () {
            $this->ins('referrers', ['company_id' => $this->cid(), 'code' => 'DRK', 'name' => 'Dr. Kamran Shah', 'kind' => 'doctor', 'is_active' => true]);
            $this->ins('referrers', ['company_id' => $this->cid(), 'code' => 'DRX', 'name' => 'Dr. Xavier', 'kind' => 'doctor', 'is_active' => true]);
            $this->ins('collection_centres', ['company_id' => $this->cid(), 'branch_id' => $this->lab['branch']->id, 'code' => 'CC1', 'name' => 'Model Town Point', 'is_active' => true]);
            $this->ins('corporate_clients', ['company_id' => $this->cid(), 'code' => 'ACME', 'name' => 'Acme Textiles', 'is_active' => true]);

            $other = $this->createLab('Other Lab');
            $this->ins('referrers', ['company_id' => $other['company']->id, 'code' => 'DRK', 'name' => 'Dr. Kamran Elsewhere', 'kind' => 'doctor', 'is_active' => true]);
        });

        $r = $this->as($this->lab['reception'])->getJson('/lab/referrers/search?q=kam')->assertOk()->json('data');
        $this->assertSame(['Dr. Kamran Shah'], array_column($r, 'name'));

        $id = $r[0]['id'];
        $this->as($this->lab['reception'])->getJson('/lab/referrers/search?id='.$id)->assertOk()->assertJsonPath('data.0.id', $id);

        $this->as($this->lab['reception'])->getJson('/lab/collection-centres/search?q=model')->assertOk()->assertJsonPath('data.0.code', 'CC1');
        $this->as($this->lab['reception'])->getJson('/lab/corporate-clients/search?q=acme')->assertOk()->assertJsonPath('data.0.code', 'ACME');
        $this->as($this->lab['reception'])->getJson('/lab/tests/search?q=lipid')->assertOk()->assertJsonPath('data.0.code', 'LIP');
    }

    // ---------------------------------------------------------------- patient summary

    public function test_patient_summary_reports_balance_due_and_open_invoices(): void
    {
        $this->openShift($this->lab);
        $patient = $this->patient($this->lab);
        $order = $this->as($this->lab['reception'])->postJson('/lab/orders', [
            'patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]], 'payments' => [['method' => 'cash', 'amount' => 100]],
        ])->assertCreated()->json('data');

        $s = $this->as($this->lab['reception'])->getJson("/lab/patients/{$patient->id}/summary")->assertOk()->json('data');
        $this->assertSame('200.00', $s['balance_due']);
        $this->assertSame('300.00', $s['billed']);
        $this->assertSame('100.00', $s['paid']);
        $this->assertSame(1, $s['order_count']);
        $this->assertSame($order['invoice']['id'], $s['open_invoices'][0]['id']);
    }

    // ---------------------------------------------------------------- coupons admin

    public function test_manager_creates_updates_and_lists_coupons_with_usage(): void
    {
        $m = $this->lab['manager'];
        $this->as($m)->postJson('/lab/coupons', ['code' => 'save10', 'name' => 'Ten off', 'kind' => 'percent', 'value' => 10, 'max_redemptions' => 3])->assertCreated()->assertJsonPath('data.code', 'save10');

        // unique per company, case-sensitive code rule, value rules
        $this->as($m)->postJson('/lab/coupons', ['code' => 'save10', 'name' => 'dup', 'kind' => 'percent', 'value' => 5])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->as($m)->postJson('/lab/coupons', ['code' => 'BAD CODE', 'name' => 'x', 'kind' => 'percent', 'value' => 5])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->as($m)->postJson('/lab/coupons', ['code' => 'BIG', 'name' => 'x', 'kind' => 'percent', 'value' => 150])->assertStatus(422)->assertJsonValidationErrors('value');
        $this->as($m)->postJson('/lab/coupons', ['code' => 'ZERO', 'name' => 'x', 'kind' => 'flat', 'value' => 0])->assertStatus(422)->assertJsonValidationErrors('value');
        $this->as($m)->postJson('/lab/coupons', ['code' => 'FT', 'name' => 'x', 'kind' => 'free_test'])->assertStatus(422)->assertJsonValidationErrors('test_id');
        $this->as($m)->postJson('/lab/coupons', ['code' => 'DATES', 'name' => 'x', 'kind' => 'flat', 'value' => 5, 'valid_from' => '2026-12-31', 'valid_to' => '2026-01-01'])->assertStatus(422)->assertJsonValidationErrors('valid_to');
        $this->as($m)->postJson('/lab/coupons', ['code' => 'FREE', 'name' => 'Free Hb', 'kind' => 'free_test', 'test_id' => $this->lab['hb']->id])->assertCreated();

        $id = Coupon::query()->withoutGlobalScopes()->where('code', 'save10')->value('id');
        $this->as($m)->patchJson("/lab/coupons/{$id}", ['code' => 'save10', 'name' => 'Ten off (updated)', 'kind' => 'percent', 'value' => 12, 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        $list = $this->as($m)->getJson('/lab/coupons')->assertOk()->json('coupons.data');
        $this->assertCount(2, $list);
        $this->assertSame(0, (int) collect($list)->firstWhere('code', 'save10')['times_used']);

        $this->as($m)->getJson('/lab/coupons?filter[kind]=free_test')->assertOk()->assertJsonCount(1, 'coupons.data');
        $this->as($m)->getJson('/lab/coupons?filter[status]=inactive')->assertOk()->assertJsonCount(1, 'coupons.data');
        $this->as($m)->getJson('/lab/coupons?filter[nonsense]=1')->assertStatus(400);
    }

    public function test_coupon_usage_shows_redemptions_after_an_order_uses_it(): void
    {
        $this->openShift($this->lab);
        $coupon = $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $this->cid()])->create(['kind' => 'percent', 'value' => 10, 'code' => 'SAVE10']));
        $patient = $this->patient($this->lab);
        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'coupon_code' => 'SAVE10', 'items' => [['type' => 'test', 'id' => $this->lab['glu']->id]]])->assertCreated();

        $show = $this->as($this->lab['manager'])->getJson("/lab/coupons/{$coupon->id}")->assertOk()->json('data');
        $this->assertSame(1, $show['times_used']);
        $this->assertCount(1, $show['redemptions']);
        $this->assertSame($patient->name, $show['redemptions'][0]->patient_name ?? $show['redemptions'][0]['patient_name']);

        $row = collect($this->as($this->lab['manager'])->getJson('/lab/coupons')->json('coupons.data'))->firstWhere('code', 'SAVE10');
        $this->assertSame(1, (int) $row['times_used']);
        $this->assertSame('20.00', number_format((float) $row['discount_given'], 2, '.', ''));
    }

    public function test_receptionist_can_view_but_not_manage_coupons(): void
    {
        $this->as($this->lab['reception'])->getJson('/lab/coupons')->assertOk();
        $this->as($this->lab['reception'])->postJson('/lab/coupons', ['code' => 'NOPE', 'name' => 'x', 'kind' => 'flat', 'value' => 5])->assertForbidden();
        $this->as($this->lab['tech'])->getJson('/lab/coupons')->assertForbidden();
    }

    // ---------------------------------------------------------------- discounts report

    public function test_discounts_report_lists_manual_and_coupon_discounts_with_totals_and_filters(): void
    {
        $this->openShift($this->lab);
        $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $this->cid()])->create(['kind' => 'percent', 'value' => 10, 'code' => 'SAVE10']));
        $patient = $this->patient($this->lab);
        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'coupon_code' => 'SAVE10', 'items' => [['type' => 'test', 'id' => $this->lab['glu']->id]]])->assertCreated();
        $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'discount' => ['mode' => 'percent', 'value' => 4, 'reason' => 'regular'], 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]]])->assertCreated();

        $r = $this->as($this->lab['manager'])->getJson('/lab/discounts')->assertOk()->json();
        $this->assertCount(2, $r['discounts']['data']);
        $this->assertSame(['coupon', 'manual'], collect($r['discounts']['data'])->pluck('source')->sort()->values()->all());

        $this->as($this->lab['manager'])->getJson('/lab/discounts?filter[source]=coupon')->assertOk()->assertJsonCount(1, 'discounts.data');
        $this->as($this->lab['manager'])->getJson('/lab/discounts?filter[patient_name]=nobody-here')->assertOk()->assertJsonCount(0, 'discounts.data');
        $this->as($this->lab['manager'])->getJson('/lab/discounts?sort=-amount')->assertOk();
        $this->as($this->lab['tech'])->getJson('/lab/discounts')->assertForbidden();
    }

    // ---------------------------------------------------------------- invoice detail lists refund approvals; payments commit outside a test transaction

    public function test_invoice_detail_includes_a_pending_refund_request_made_on_one_of_its_payments(): void
    {
        $this->openShift($this->lab);
        $patient = $this->patient($this->lab);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]], 'payments' => [['method' => 'cash', 'amount' => 300]]])->assertCreated()->json('data');
        $paymentId = DB::table('payments')->where('invoice_id', $o['invoice']['id'])->value('id');

        $this->as($this->lab['reception'])->postJson('/lab/approvals', ['kind' => 'refund', 'subject_id' => $paymentId, 'reason' => 'cancelled', 'payload' => ['amount' => 100, 'method' => 'cash']])->assertCreated();

        $approvals = $this->as($this->lab['manager'])->getJson('/lab/invoices/'.$o['invoice']['id'])->assertOk()->json('approvals');
        $this->assertCount(1, $approvals);
        $this->assertSame('refund', $approvals[0]['kind']);
    }

    // ---------------------------------------------------------------- print data: decrypted phone, cashier on an invoice-level receipt

    public function test_print_data_shows_the_decrypted_phone_and_the_cashier(): void
    {
        $this->openShift($this->lab);
        $patient = $this->patient($this->lab, ['phone' => '0300-7654321']);
        $o = $this->as($this->lab['reception'])->postJson('/lab/orders', ['patient_id' => $patient->id, 'items' => [['type' => 'test', 'id' => $this->lab['hb']->id]], 'payments' => [['method' => 'cash', 'amount' => 300]]])->assertCreated()->json('data');

        $builder = app(PrintDataBuilder::class);
        $invoice = $this->asSystem(fn () => Invoice::query()->withoutGlobalScopes()->findOrFail($o['invoice']['id']));
        $data = $this->inLab($this->lab, fn () => $builder->receipt($invoice, null));

        $this->assertSame($this->lab['reception']->name, $data['cashier']);
        $this->assertSame('0300-7654321', $this->inLab($this->lab, fn () => $builder->invoice($invoice))['patient']['phone']);
    }
}
