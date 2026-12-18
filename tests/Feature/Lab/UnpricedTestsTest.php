<?php

namespace Tests\Feature\Lab;

use App\Models\Catalog\Test;
use App\Support\Rbac\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Tests nobody priced yet: flagged at the counter, priced only by holders of orders.price_override (audited), fixed on the Missing prices screen. */
class UnpricedTestsTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    private Test $us;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Unpriced Lab');
        $this->us = $this->asSystem(fn () => Test::factory()->state(['company_id' => $this->lab['company']->id, 'department_id' => $this->lab['hb']->department_id])->create(['code' => 'USABD', 'name' => 'Ultrasound Abdomen', 'base_price' => 0]));
        $this->openShift($this->lab);
    }

    private function grant(string $permission, $user): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->lab['company']->id);
        $user->givePermissionTo($permission);
        $registrar->setPermissionsTeamId(null);
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }

    private function order(array $item, array $extra = [], $by = null)
    {
        return $this->as($by ?? $this->lab['reception'])->postJson('/lab/orders', $extra + ['patient_id' => $this->patient($this->lab)->id, 'items' => [$item + ['type' => 'test', 'id' => $this->us->id]]]);
    }

    public function test_default_roles_follow_the_policy(): void
    {
        $map = PermissionCatalog::defaultRoles();
        $this->assertContains('orders.price_override', $map['Owner']);
        $this->assertContains('orders.price_override', $map['Branch Manager']);
        $this->assertNotContains('orders.price_override', $map['Receptionist']);
    }

    public function test_catalog_lookup_and_quote_flag_unpriced_tests(): void
    {
        $rows = collect($this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=USABD')->assertOk()->json('data'));
        $this->assertTrue($rows->firstWhere('code', 'USABD')['price_needed']);
        $hb = collect($this->as($this->lab['reception'])->getJson('/lab/lookup/catalog?q=HB')->assertOk()->json('data'))->firstWhere('code', 'HB');
        $this->assertFalse($hb['price_needed']);

        $q = $this->as($this->lab['reception'])->postJson('/lab/orders/quote', ['patient_id' => $this->patient($this->lab)->id, 'items' => [['type' => 'test', 'id' => $this->us->id]]])->assertOk();
        $this->assertTrue($q->json('data.lines.0.price_needed'));
        $this->assertSame(1, $q->json('data.unpriced_count'));
        $this->assertFalse($q->json('data.can_override_price'));
    }

    public function test_receptionist_without_the_permission_cannot_order_an_unpriced_test_even_with_a_payment(): void
    {
        $before = DB::table('orders')->count();
        $r = $this->order(['price' => 500], ['payments' => [['method' => 'cash', 'amount' => 500]]])->assertStatus(422);

        $this->assertSame('price_needed', $r->json('reason'));
        $this->assertStringContainsString('Ultrasound Abdomen has no price', $r->json('message'));
        $this->assertFalse($r->json('context.can_override'));
        $this->assertSame($before, DB::table('orders')->count(), 'nothing was written');
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_holder_of_the_permission_prices_the_line_and_the_override_is_audited(): void
    {
        $this->grant('orders.price_override', $this->lab['reception']);

        $this->order([])->assertStatus(422)->assertJsonPath('context.can_override', true);

        $r = $this->order(['price' => 750], ['payments' => [['method' => 'cash', 'amount' => 750]]])->assertCreated();
        $this->assertSame('750.00', $r->json('data.invoice.total'));
        $this->assertSame('0.00', $r->json('data.invoice.balance'));
        $this->assertSame('0.00', (string) DB::table('tests')->where('id', $this->us->id)->value('base_price'), 'not saved as the test price unless asked');

        $audit = DB::table('audit_logs')->where('auditable_id', $r->json('data.order.id'))->whereRaw("new_values->>'action' = 'price_override'")->first();
        $this->assertNotNull($audit);
        $values = json_decode($audit->new_values, true);
        $this->assertSame('USABD', $values['test_code']);
        $this->assertSame('750.00', $values['price']);
        $this->assertFalse($values['saved_as_test_price']);
        $this->assertSame($this->lab['reception']->id, $values['by']);
    }

    public function test_save_as_test_price_needs_price_list_rights_and_prices_later_orders(): void
    {
        $reception = $this->lab['reception'];
        $this->grant('orders.price_override', $reception);

        $this->order(['price' => 400, 'save_as_price' => true])->assertStatus(403)->assertJsonPath('reason', 'price_save_forbidden');
        $this->assertSame(0, DB::table('orders')->count(), 'refused as a whole');

        $this->order(['price' => 400, 'save_as_price' => true], [], $this->lab['manager'])->assertCreated();
        $this->assertSame('400.00', (string) DB::table('tests')->where('id', $this->us->id)->value('base_price'));

        // the next order is priced from the catalog: no override needed
        $again = $this->order([], [], $reception)->assertCreated();
        $this->assertSame('400.00', $again->json('data.invoice.total'));
    }

    public function test_missing_prices_screen_lists_edits_and_is_isolated_per_company(): void
    {
        $other = $this->createLab('Other Lab');
        $this->asSystem(fn () => Test::factory()->state(['company_id' => $other['company']->id])->create(['code' => 'OTHERUS', 'name' => 'Other Ultrasound', 'base_price' => 0]));

        $this->as($this->lab['reception'])->getJson('/admin/api/catalog/missing-prices')->assertForbidden();

        $list = $this->as($this->lab['manager'])->getJson('/admin/api/catalog/missing-prices?filter[search]=ultra')->assertOk();
        $codes = collect($list->json('data'))->pluck('code')->all();
        $this->assertSame(['USABD'], $codes, 'only this company, only unpriced');

        $this->as($this->lab['manager'])->putJson('/admin/api/catalog/missing-prices/'.$this->us->id, ['price' => 0])->assertStatus(422);
        $this->as($this->lab['manager'])->putJson('/admin/api/catalog/missing-prices/'.$this->us->id, ['price' => 1200])->assertOk()->assertJsonPath('data.remaining', 0);
        $this->assertSame('1200.00', (string) DB::table('tests')->where('id', $this->us->id)->value('base_price'));
        $this->assertSame([], $this->as($this->lab['manager'])->getJson('/admin/api/catalog/missing-prices')->json('data'));
        $this->assertTrue(DB::table('audit_logs')->where('auditable_id', $this->us->id)->whereRaw("new_values->>'action' = 'test_price_set'")->exists());

        // another company's test cannot be priced from here
        $foreign = (string) DB::table('tests')->where('company_id', $other['company']->id)->where('code', 'OTHERUS')->value('id');
        $this->as($this->lab['manager'])->putJson('/admin/api/catalog/missing-prices/'.$foreign, ['price' => 10])->assertNotFound();
        $this->assertSame('0.00', (string) DB::table('tests')->where('id', $foreign)->value('base_price'));
    }

    public function test_dashboard_hint_counts_unpriced_tests_for_managers_only(): void
    {
        $this->as($this->lab['manager'])->withHeaders(['Accept' => 'text/html'])->get('/dashboard')->assertInertia(fn ($p) => $p->where('missing_prices', 1));
        $this->as($this->lab['reception'])->withHeaders(['Accept' => 'text/html'])->get('/dashboard')->assertInertia(fn ($p) => $p->where('missing_prices', null));
    }
}
