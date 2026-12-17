<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Coupon;
use App\Models\Billing\CouponRedemption;
use App\Models\Billing\Discount;
use App\Models\Billing\DiscountPolicy;
use App\Models\Billing\Invoice;
use App\Models\Billing\Waiver;
use App\Models\Catalog\Test as CatalogTest;
use App\Models\Platform\Setting;
use App\Services\DiscountAuthority;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AssertsPostgresRejects;
use Tests\TestCase;

class CouponWaiverTest extends TestCase
{
    use AssertsPostgresRejects, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->createLab('Coupon Lab');
    }

    private function coupon(array $attrs = []): Coupon
    {
        return $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $this->lab['company']->id])->create($attrs))->refresh();
    }

    private function invoice(): Invoice
    {
        return $this->asSystem(fn () => Invoice::factory()->issued(2000)->forBranch($this->lab['branch'])->create());
    }

    public function test_coupon_kinds_are_validated_by_the_database(): void
    {
        $test = $this->asSystem(fn () => CatalogTest::factory()->state(['company_id' => $this->lab['company']->id])->create());

        $this->assertPgRejects(fn () => $this->coupon(['kind' => 'percent', 'value' => 150]), 'coupons_check');
        $this->assertPgRejects(fn () => $this->coupon(['kind' => 'flat', 'value' => 0]), 'coupons_check');
        $this->assertPgRejects(fn () => $this->coupon(['kind' => 'free_test', 'value' => 0]), 'coupons_check');
        $this->assertPgRejects(fn () => $this->coupon(['kind' => 'percent', 'value' => 10, 'test_id' => $test->id]), 'coupons_check');
        $this->assertPgRejects(fn () => $this->coupon(['valid_from' => now(), 'valid_to' => now()->subDay()]), 'coupons_check');

        $free = $this->coupon(['kind' => 'free_test', 'value' => 0, 'test_id' => $test->id, 'max_per_patient' => 1]);
        $this->assertSame($test->id, $free->test_id);
    }

    public function test_code_is_unique_per_company_ignoring_case_and_deleted_rows(): void
    {
        $c = $this->coupon(['code' => 'RAMZAN25']);
        $this->assertPgRejects(fn () => $this->coupon(['code' => 'ramzan25']), 'coupons_code_uq');

        $other = $this->createLab('Other');
        $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $other['company']->id])->create(['code' => 'RAMZAN25']));

        $this->actingAs($this->lab['owner']);
        $c->delete();
        $this->coupon(['code' => 'RAMZAN25']);
        $this->assertSame(1, Coupon::query()->count());
    }

    public function test_validity_window_and_net_usage_count(): void
    {
        $c = $this->coupon(['valid_from' => now()->subDay(), 'valid_to' => now()->addDay(), 'max_redemptions' => 5]);
        $this->assertTrue($c->isRedeemableAt());
        $this->assertFalse($c->isRedeemableAt(now()->addDays(2)));
        $this->assertFalse($this->coupon(['is_active' => false])->isRedeemableAt());

        $this->actingAs($this->lab['owner']);
        $inv = $this->invoice();
        $mk = fn (array $a = []) => $this->asSystem(fn () => CouponRedemption::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'coupon_id' => $c->id, 'invoice_id' => $inv->id, 'redeemed_by' => $this->lab['owner']->id])->create($a))->refresh();

        $first = $mk();
        $mk();
        $this->assertSame(2, $c->timesUsed());

        $mk(['entry_type' => 'reverse', 'reverses_id' => $first->id]);
        $this->assertSame(1, $c->timesUsed());
    }

    public function test_redemptions_are_append_only_and_reversals_are_unique(): void
    {
        $c = $this->coupon();
        $inv = $this->invoice();
        $r = $this->asSystem(fn () => CouponRedemption::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'coupon_id' => $c->id, 'invoice_id' => $inv->id, 'redeemed_by' => $this->lab['owner']->id])->create())->refresh();

        $this->assertPgRejects(fn () => DB::table('coupon_redemptions')->where('id', $r->id)->update(['amount' => 0]), 'append-only');
        $this->assertPgRejects(fn () => DB::table('coupon_redemptions')->where('id', $r->id)->delete(), 'append-only');

        $reverse = fn () => $this->asSystem(fn () => CouponRedemption::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'coupon_id' => $c->id, 'invoice_id' => $inv->id, 'redeemed_by' => $this->lab['owner']->id])->create(['entry_type' => 'reverse', 'reverses_id' => $r->id]));
        $reverse();
        $this->assertPgRejects($reverse, 'coupon_redemptions_one_reversal_uq');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => CouponRedemption::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'coupon_id' => $c->id, 'invoice_id' => $inv->id, 'redeemed_by' => $this->lab['owner']->id])->create(['entry_type' => 'reverse', 'reverses_id' => null])), 'coupon_redemptions_check');

        $this->actingAs($this->lab['owner']);
        $this->expectException(LogicException::class);
        $r->update(['amount' => 1]);
    }

    public function test_redemption_cannot_use_another_companys_coupon_or_invoice(): void
    {
        $other = $this->createLab('Other');
        $foreignCoupon = $this->asSystem(fn () => Coupon::factory()->state(['company_id' => $other['company']->id])->create());
        $inv = $this->invoice();

        $this->assertPgRejects(fn () => $this->asSystem(fn () => CouponRedemption::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'coupon_id' => $foreignCoupon->id, 'invoice_id' => $inv->id, 'redeemed_by' => $this->lab['owner']->id])->create()), 'violates foreign key');
    }

    public function test_discount_policy_limits_by_role_and_permission_with_branch_override(): void
    {
        $this->asSystem(function () {
            foreach ([['role', 'Receptionist', 5], ['role', 'Branch Manager', 15], ['permission', 'discounts.approve', 100]] as [$type, $name, $pct]) {
                DiscountPolicy::factory()->state(['company_id' => $this->lab['company']->id])->create(['scope_type' => $type, 'scope_name' => $name, 'max_percent' => $pct]);
            }
        });

        $recep = $this->staff($this->lab, 'Receptionist');
        $manager = $this->staff($this->lab, 'Branch Manager');
        $accountant = $this->staff($this->lab, 'Accountant');
        $phleb = $this->staff($this->lab, 'Phlebotomist');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->lab['company']->id);

        $auth = app(DiscountAuthority::class);
        $this->actingAs($recep);
        $this->assertSame(5.0, $auth->limitFor($recep)['percent']);
        $this->assertFalse($auth->needsApproval($recep, 5));
        $this->assertTrue($auth->needsApproval($recep, 6));

        $this->actingAs($manager);
        // manager has the role limit (15) AND discounts.approve (100): the best applicable limit wins
        $this->assertSame(100.0, $auth->limitFor($manager)['percent']);
        $this->actingAs($accountant);
        $this->assertSame(100.0, $auth->limitFor($accountant)['percent']);
        $this->actingAs($phleb);
        $this->assertSame(0.0, $auth->limitFor($phleb)['percent']);
        $this->assertTrue($auth->needsApproval($phleb, 1));

        // a stricter branch row replaces the company row for the same role
        $branch = $this->asSystem(fn () => $this->lab['company']->branches()->create(['code' => 'N', 'name' => 'North']));
        $this->asSystem(fn () => DiscountPolicy::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $branch->id])->create(['scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => 2]));
        $this->assertPgRejects(fn () => $this->asSystem(fn () => DiscountPolicy::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $branch->id])->create(['scope_type' => 'role', 'scope_name' => 'receptionist'])), 'discount_policies_scope_uq');
        $this->assertPgRejects(fn () => $this->asSystem(fn () => DiscountPolicy::factory()->state(['company_id' => $this->lab['company']->id])->create(['max_percent' => 101])), 'discount_policies_max_percent_check');
    }

    public function test_waiver_needs_reason_approver_and_money_flows_through_a_discount_row(): void
    {
        $path = $this->staff($this->lab, 'Pathologist');
        $recep = $this->staff($this->lab, 'Receptionist');
        $inv = $this->invoice();

        $make = fn (array $a = []) => $this->asSystem(fn () => Waiver::factory()->state(['company_id' => $this->lab['company']->id, 'branch_id' => $this->lab['branch']->id, 'invoice_id' => $inv->id, 'requested_by' => $recep->id, 'approved_by' => $path->id])->create($a))->refresh();

        $this->assertPgRejects(fn () => $make(['reason' => '   ']), 'waivers_reason_check');
        $this->assertPgRejects(fn () => $make(['amount' => 0]), 'waivers_amount_check');
        $this->assertPgRejects(fn () => $make(['approved_by' => $recep->id]), 'waivers_check'); // nobody approves their own request (except the owner)
        $this->assertPgRejects(fn () => $make(['category' => 'sales']), 'waivers_category_check');

        $selfOwner = $make(['category' => 'owner', 'requested_by' => $this->lab['owner']->id, 'approved_by' => $this->lab['owner']->id]);
        $this->assertSame('owner', $selfOwner->category);

        $w = $make(['amount' => 500]);
        $did = $this->ins('discounts', ['company_id' => $this->lab['company']->id, 'invoice_id' => $inv->id, 'mode' => 'amount', 'value' => 500, 'amount' => 500, 'reason' => 'Waiver: '.$w->category, 'requested_by' => $recep->id, 'approved_by' => $path->id, 'approved_at' => now(), 'source' => 'waiver', 'waiver_id' => $w->id]);
        $d = $this->asSystem(fn () => Discount::query()->findOrFail($did));

        $this->assertSame('waiver', $d->source);
        $this->actingAs($this->lab['owner']);
        $this->assertSame($did, $w->discounts()->sole()->id);
    }

    public function test_discount_source_must_match_its_link(): void
    {
        $inv = $this->invoice();
        $c = $this->coupon();
        $u = $this->lab['owner']->id;
        $row = fn (array $x) => DB::table('discounts')->insert(['id' => (string) Str::uuid7(), 'company_id' => $this->lab['company']->id, 'invoice_id' => $inv->id, 'mode' => 'amount', 'value' => 10, 'amount' => 10, 'reason' => 'x', 'requested_by' => $u] + $x);

        $this->assertPgRejects(fn () => $row(['source' => 'coupon']), 'discounts_source_chk');
        $this->assertPgRejects(fn () => $row(['source' => 'manual', 'coupon_id' => $c->id]), 'discounts_source_chk');
        $row(['source' => 'coupon', 'coupon_id' => $c->id]);
        $this->assertSame(1, DB::table('discounts')->where('coupon_id', $c->id)->count());
    }

    public function test_commission_basis_defaults_to_net_and_is_a_company_setting(): void
    {
        $this->actingAs($this->lab['owner']);
        $this->assertSame('net', Setting::commissionBasis());

        Setting::put('commission', 'commission.basis', 'gross');
        $this->assertSame('gross', Setting::commissionBasis());

        $other = $this->createLab('Other');
        $this->actingAs($other['owner']);
        $this->assertSame('net', Setting::commissionBasis());
    }

    public function test_coupons_are_isolated_between_companies(): void
    {
        $c = $this->coupon();
        $other = $this->createLab('Other');
        $this->actingAs($other['owner']);
        $this->assertNull(Coupon::query()->find($c->id));
    }
}
