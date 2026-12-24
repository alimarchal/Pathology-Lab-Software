<?php

namespace Tests\Feature\Billing;

use App\Models\Billing\Invoice;
use App\Services\Reports\Print\InvoiceLayout;
use App\Services\Reports\Print\PrintDataBuilder;
use App\Support\Lab\LabDay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** Kinds of discount with a ceiling, free of charge, personal and role limits, and the list of patients who owe money. */
class DiscountTypesAndDuesTest extends TestCase
{
    use BuildsLabFixtures, RefreshDatabase;

    /** @var array<string, mixed> */
    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootLab('Dues Lab');
        $this->limit(30);
        $this->openShift($this->lab);
    }

    private function limit(float $percent): void
    {
        $this->asSystem(function () use ($percent) {
            DB::table('discount_policies')->where('company_id', $this->lab['company']->id)->delete();
            $this->ins('discount_policies', ['company_id' => $this->lab['company']->id, 'scope_type' => 'role', 'scope_name' => 'Receptionist', 'max_percent' => $percent, 'requires_reason' => true]);
        });
    }

    /** HB 300 + GLU 200 = 500. */
    private function order(array $over = [], string $who = 'reception'): TestResponse
    {
        return $this->as($this->lab[$who])->postJson('/lab/orders', $over + [
            'patient_id' => $this->patient($this->lab)->id,
            'items' => [['type' => 'test', 'id' => $this->lab['hb']->id], ['type' => 'test', 'id' => $this->lab['glu']->id]],
        ]);
    }

    public function test_a_type_is_recorded_needs_no_written_reason_and_never_gives_more_than_its_ceiling(): void
    {
        $d = $this->order(['discount' => ['type' => 'senior', 'mode' => 'percent', 'value' => 20]])->assertCreated()->json('data');
        $this->assertSame('400.00', $d['invoice']['total']);
        $row = $this->asSystem(fn () => DB::table('discounts')->where('invoice_id', $d['invoice']['id'])->first());
        $this->assertSame(['senior', 'Senior citizen', 'Senior citizen'], [$row->type_key, $row->type_name, $row->reason]);

        $this->order(['discount' => ['type' => 'senior', 'mode' => 'percent', 'value' => 21]])->assertStatus(422)->assertJsonPath('reason', 'discount_type_limit');
        $this->order(['discount' => ['type' => 'senior', 'mode' => 'amount', 'value' => 101]], 'owner')->assertStatus(422);
        $this->order(['discount' => ['type' => 'nonsense', 'mode' => 'percent', 'value' => 1]])->assertStatus(422)->assertJsonPath('reason', 'discount_type_unknown');
        $this->order(['discount' => ['mode' => 'percent', 'value' => 1]])->assertStatus(422)->assertJsonValidationErrorFor('discount.reason');
    }

    public function test_free_of_charge_waits_for_an_approver_and_then_nothing_is_due(): void
    {
        $d = $this->order(['discount' => ['type' => 'free', 'mode' => 'percent', 'value' => 100]])->assertCreated()->json('data');
        $this->assertSame('500.00', $d['invoice']['total']);
        $this->as($this->lab['manager'])->postJson("/lab/approvals/{$d['pending_approvals'][0]['id']}/approve")->assertOk();

        $inv = $this->asSystem(fn () => DB::table('invoices')->where('id', $d['invoice']['id'])->first());
        $this->assertSame(['0.00', '0.00', 'paid'], [$inv->total, $inv->balance, $inv->status]);
        $this->assertSame('free', $this->asSystem(fn () => DB::table('discounts')->where('invoice_id', $inv->id)->value('type_key')));

        $free = $this->order(['discount' => ['type' => 'free', 'mode' => 'percent', 'value' => 100]], 'manager')->assertCreated()->json('data');
        $this->assertSame('0.00', $free['invoice']['total'], 'an approver gives it at once');
        $this->as($this->lab['manager'])->postJson("/lab/orders/{$free['order']['id']}/cancel", ['reason' => 'patient left'])->assertOk();
        $this->assertSame('void', $this->asSystem(fn () => DB::table('invoices')->where('id', $free['invoice']['id'])->value('status')));
    }

    public function test_a_limit_written_on_the_person_counts_for_receptionists_and_approvers(): void
    {
        $this->asSystem(fn () => DB::table('users')->where('id', $this->lab['reception']->id)->update(['discount_limit_percent' => 5]));
        $this->asSystem(fn () => DB::table('users')->where('id', $this->lab['manager']->id)->update(['discount_limit_percent' => 25]));
        $this->lab['reception']->refresh();
        $this->lab['manager']->refresh();

        $try = fn (int $pct, string $who) => $this->order(['discount' => ['mode' => 'percent', 'value' => $pct, 'reason' => 'regular']], $who)->assertCreated()->json('data');
        $this->assertCount(0, $try(5, 'reception')['pending_approvals']);
        $this->assertCount(1, $try(6, 'reception')['pending_approvals'], 'the role allows 30, the person 5');
        $this->assertCount(0, $try(25, 'manager')['pending_approvals']);
        $this->assertCount(1, $try(26, 'manager')['pending_approvals']);
        $this->as($this->lab['reception'])->getJson('/lab/discount-types')->assertOk()->assertJsonPath('data.limit.percent', 5)->assertJsonPath('data.types.0.key', 'senior');
    }

    public function test_small_discounts_on_one_invoice_cannot_add_up_past_the_limit(): void
    {
        $id = $this->order()->assertCreated()->json('data.invoice.id');
        $give = fn (float $v) => $this->as($this->lab['reception'])->postJson("/lab/invoices/{$id}/discount", ['type' => 'needy', 'mode' => 'amount', 'value' => $v]);

        $give(100)->assertOk()->assertJsonPath('data.applied', true)->assertJsonPath('data.invoice.balance', '400.00');
        $give(50)->assertOk()->assertJsonPath('data.invoice.balance', '350.00');
        $give(10)->assertStatus(202)->assertJsonPath('data.applied', false)->assertJsonPath('data.invoice.balance', '350.00');
        $this->as($this->lab['tech'])->postJson("/lab/invoices/{$id}/discount", ['type' => 'needy', 'mode' => 'amount', 'value' => 1])->assertForbidden();
    }

    public function test_the_owner_sets_types_and_role_limits_and_a_receptionist_cannot(): void
    {
        $this->as($this->lab['reception'])->getJson('/settings/discounts')->assertForbidden();
        $this->as($this->lab['reception'])->putJson('/settings/discounts', ['limits' => []])->assertForbidden();

        // a limit stored for one branch is shown, and replaced by what the owner sets for the lab
        $this->asSystem(fn () => DB::table('discount_policies')->where('company_id', $this->lab['company']->id)->update(['branch_id' => $this->lab['branch']->id]));
        $p = $this->as($this->lab['owner'])->getJson('/settings/discounts')->assertOk()->json();
        $this->assertSame(30, $p['limits'][array_search('Receptionist', array_column($p['limits'], 'role'), true)]['max_percent']);
        $types = [['key' => null, 'name' => 'Army family', 'name_ur' => 'فوجی خاندان', 'mode' => 'percent', 'value' => 15, 'max_percent' => 15, 'active' => true], ['active' => false] + $p['types'][4]];
        $this->putJson('/settings/discounts', ['types' => $types, 'limits' => [['role' => 'Receptionist', 'max_percent' => 15, 'max_amount' => 60]]])->assertOk()->assertJsonCount(2, 'data.types');
        $this->putJson('/settings/discounts', ['types' => [['value' => 16] + $types[0]]])->assertStatus(422);

        $offered = $this->as($this->lab['reception'])->getJson('/lab/discount-types')->assertOk()->assertJsonCount(1, 'data.types')->json('data');
        $this->assertSame(['Army family', 15, 60], [$offered['types'][0]['name'], $offered['limit']['percent'], $offered['limit']['amount']]);
        $this->order(['discount' => ['type' => 'free', 'mode' => 'percent', 'value' => 100]])->assertStatus(422);
        $this->assertCount(1, $this->order(['discount' => ['type' => $offered['types'][0]['key'], 'mode' => 'percent', 'value' => 15]])->assertCreated()->json('data.pending_approvals'), '75 is above the 60 allowed');
    }

    public function test_dues_are_listed_per_patient_and_one_payment_settles_the_oldest_invoice_first(): void
    {
        $p = $this->patient($this->lab);
        $first = $this->order(['patient_id' => $p->id])->json('data.invoice.id');
        $second = $this->order(['patient_id' => $p->id])->json('data.invoice.id');
        $this->asSystem(fn () => DB::table('invoices')->where('id', $first)->update(['issued_at' => now()->subDays(20), 'due_date' => now()->subDays(13)->toDateString()]));

        $list = $this->as($this->lab['reception'])->getJson('/billing/dues')->assertOk()->json();
        $this->assertCount(1, $list['dues']['data']);
        $this->assertSame([2, '1000.00', '1000.00', '1000.00'], [$list['dues']['data'][0]['invoices'], $list['dues']['data'][0]['balance'], $list['totals']['all']['amount'], $list['totals']['overdue']['amount']]);

        $this->postJson("/lab/dues/{$p->id}/collect", ['amount' => 1000.01, 'method' => 'cash'])->assertStatus(422);
        $this->postJson("/lab/dues/{$p->id}/collect", ['amount' => 600, 'method' => 'cash'])->assertCreated()->assertJsonCount(2, 'data.payments');
        $bal = $this->asSystem(fn () => DB::table('invoices')->whereIn('id', [$first, $second])->pluck('balance', 'id'));
        $this->assertSame(['0.00', '400.00'], [$bal[$first], $bal[$second]]);
        $this->getJson("/lab/dues/{$p->id}")->assertOk()->assertJsonPath('data.balance', '400.00')->assertJsonCount(1, 'data.invoices');
    }

    public function test_a_promise_hides_the_patient_until_its_date_and_an_old_promise_does_not_haunt_a_new_debt(): void
    {
        $p = $this->patient($this->lab);
        $this->order(['patient_id' => $p->id])->assertCreated();
        $seen = fn (string $view) => count($this->as($this->lab['reception'])->getJson("/billing/dues?filter[view]={$view}")->assertOk()->json('dues.data'));

        $this->assertSame([1, 0, 0], [$seen('collect'), $seen('promised'), $seen('broken')]);
        $this->postJson("/lab/dues/{$p->id}/follow-up", ['kind' => 'promise', 'promised_date' => now()->addDays(5)->toDateString(), 'note' => 'after salary'])->assertCreated();
        $this->assertSame([0, 1, 0], [$seen('collect'), $seen('promised'), $seen('broken')]);

        $this->travel(7)->days();
        $this->assertSame([1, 0, 1], [$seen('collect'), $seen('promised'), $seen('broken')]);

        $this->asSystem(fn () => DB::table('invoices')->where('patient_id', $p->id)->update(['issued_at' => now()]));
        $this->assertSame([1, 0, 0], [$seen('collect'), $seen('promised'), $seen('broken')], 'the promise was for an older debt');
    }

    public function test_a_reminder_gives_a_whatsapp_link_when_no_account_is_connected_and_other_roles_and_labs_are_shut_out(): void
    {
        $p = $this->patient($this->lab, ['phone' => '03001234567']);
        $this->order(['patient_id' => $p->id])->assertCreated();
        $r = $this->as($this->lab['reception'])->postJson("/lab/dues/{$p->id}/remind", ['locale' => 'en'])->assertOk()->json('data');
        $this->assertFalse($r['sent']);
        $this->assertStringStartsWith('https://wa.me/923001234567?text=', $r['link']);
        $this->assertStringContainsString('Rs 500', rawurldecode($r['link']));
        $this->assertNotNull($this->getJson('/billing/dues')->json('dues.data.0.reminded_at'));

        $this->as($this->lab['tech'])->getJson('/billing/dues')->assertForbidden();
        $this->as($this->lab['tech'])->postJson("/lab/dues/{$p->id}/collect", ['amount' => 1, 'method' => 'cash'])->assertForbidden();
        $other = $this->bootLab('Other Lab');
        $this->as($other['reception'])->getJson("/lab/dues/{$p->id}")->assertNotFound();
        $this->assertSame([], $this->getJson('/billing/dues')->assertOk()->json('dues.data'));
    }

    /** 19:30 UTC is half past midnight of the next day in Karachi: "today" there has begun, and the lists must agree. */
    public function test_a_day_filter_starts_at_midnight_of_the_lab_not_of_utc(): void
    {
        $this->asSystem(fn () => DB::table('companies')->where('id', $this->lab['company']->id)->update(['timezone' => 'Asia/Karachi']));
        LabDay::flush();
        $this->travelTo('2026-12-24 18:30:00');   // 23:30 on the 24th
        $this->order()->assertCreated();
        $this->travelTo('2026-12-24 19:30:00');   // 00:30 on the 25th
        $new = $this->order()->assertCreated()->json('data');

        $this->assertSame('2026-12-25', LabDay::today());
        $list = $this->as($this->lab['reception'])->getJson('/orders?filter[from]=2026-12-25&filter[to]=2026-12-25')->assertOk()->json('orders.data');
        $this->assertSame([$new['order']['id']], array_column($list, 'id'));
        $this->assertCount(1, $this->getJson('/billing?filter[from]=2026-12-24&filter[to]=2026-12-24')->assertOk()->json('invoices.data'));
        LabDay::flush();
    }

    public function test_the_invoice_names_the_kind_of_discount_and_a_free_or_void_one_asks_for_nothing(): void
    {
        $html = function (string $invoice, string $format): string {
            $pdf = $this->inLab($this->lab, fn () => app(InvoiceLayout::class)->render(app(PrintDataBuilder::class)->invoice(Invoice::query()->findOrFail($invoice)), $format, false)['pdf']);

            return (string) preg_replace('/\s+/u', ' ', $this->pdfText($pdf));
        };
        $free = $this->order(['discount' => ['type' => 'free', 'mode' => 'percent', 'value' => 100]], 'manager')->assertCreated()->json('data');
        foreach (['a4', 'thermal'] as $format) {
            $text = $html($free['invoice']['id'], $format);
            $this->assertStringContainsString('Discount (Free of charge)', $text, $format);
            $this->assertStringContainsString('FREE', $text, $format);
            $this->assertStringNotContainsString('DUE', $text, $format);
        }

        $due = $this->order()->assertCreated()->json('data');
        $this->assertStringContainsString('Balance due 500.00', $html($due['invoice']['id'], 'a4'));
        $this->as($this->lab['manager'])->postJson("/lab/orders/{$due['order']['id']}/cancel", ['reason' => 'patient left'])->assertOk();
        $this->assertStringContainsString('Balance due 0.00', $html($due['invoice']['id'], 'a4'));
    }

    protected function pdfText(string $pdf): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rpt').'.pdf';
        file_put_contents($path, $pdf);
        $text = (string) shell_exec('pdftotext -layout '.escapeshellarg($path).' - 2>/dev/null');
        @unlink($path);

        return $text;
    }
}
